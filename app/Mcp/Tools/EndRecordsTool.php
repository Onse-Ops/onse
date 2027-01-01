<?php

namespace App\Mcp\Tools;

use App\Actions\Holding\SaveOwnership;
use App\Compliance\DirectorAccess;
use App\Enums\EngagementStatus;
use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Payroll\CompensationUsage;
use App\People\SaveCompensation;
use App\Support\Holding\HoldingLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('end-records')]
#[Description('Set the last day (inclusive) of an engagement, a pay record, a shareholding or an officer role — e.g. someone left, a contract ended, shares were sold, a director resigned. Nothing is deleted: history stays. Name the record by id, or by entity + person (engagement, pay, officer; add role when the person holds several) or entity + owner_entity/owner_person (shareholding; add share_class when there are several): the current, not yet ended record is used. An engagement whose last day is today or earlier becomes ended. The same checks as the app apply: pay used in approved payroll cannot end before the months it paid, pay periods may not overlap, shareholdings stay within 100%.')]
class EndRecordsTool extends BatchTool
{
    /** Kind => the module its records belong to. */
    private const KINDS = [
        'engagement' => Module::Employment,
        'pay' => Module::Employment,
        'shareholding' => Module::Structure,
        'officer' => Module::Structure,
    ];

    /** @return list<string> the kinds whose module is on */
    private static function kinds(): array
    {
        return array_keys(array_filter(self::KINDS, Modules::on(...)));
    }

    public function shouldRegister(): bool
    {
        return self::kinds() !== [];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $data = $this->validate($item, [
            'kind' => ['required', Rule::in(self::kinds())],
            'id' => ['nullable', 'integer'],
            'end_date' => ['required', 'date_format:Y-m-d'],
        ]);
        $id = isset($data['id']) ? (int) $data['id'] : null;
        $end = (string) $data['end_date'];

        return match ($data['kind']) {
            'engagement' => $this->engagement($user, $item, $id, $end),
            'pay' => $this->pay($user, $item, $id, $end),
            'shareholding' => $this->shareholding($user, $item, $id, $end),
            default => $this->officer($user, $item, $id, $end),
        };
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function engagement(User $user, array $item, ?int $id, string $end): array
    {
        $engagement = $id !== null
            ? Engagement::query()->whereKey($id)->first()
            : $this->currentEngagement($user, $item, Permission::PeopleManage);
        if ($engagement === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($user)->authorize(Permission::PeopleManage->value, $engagement->entity_id);
        $this->validate(['end_date' => $end, 'start_date' => $engagement->start_date->toDateString()], [
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        // Payroll prorates to the last day; once it has passed, the engagement is over.
        $engagement->update(['end_date' => $end, ...($end <= now()->toDateString() ? ['status' => EngagementStatus::Ended] : [])]);

        return ['kind' => 'engagement', 'id' => $engagement->id, 'end_date' => $end, 'status' => $engagement->status->value];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function pay(User $user, array $item, ?int $id, string $end): array
    {
        if ($id !== null) {
            $compensation = Compensation::query()->with('engagement')->whereKey($id)->first();
        } else {
            $engagement = $this->currentEngagement($user, $item, Permission::CompensationManage);
            $compensation = $this->one($engagement->compensations()->getQuery()->reorder()->whereNull('effective_to'), __('No open pay record: give its id.'), 'id');
        }
        if ($compensation === null) {
            throw new AuthorizationException;
        }
        $engagement = $compensation->engagement;
        Gate::forUser($user)->authorize(Permission::CompensationManage->value, $engagement->entity_id);

        // Read under the pay lock (this item runs in a transaction), so a
        // concurrent edit is not overwritten with the values read before it.
        CompensationUsage::lock($engagement->id);
        $compensation->refresh();

        // The stored record with only its end date changed, through the pay form's rules.
        $data = $this->validate([
            'amount' => $compensation->amount,
            'currency_code' => $compensation->currency_code,
            'period' => $compensation->period->value,
            'is_gross' => $compensation->is_gross,
            'payout_method' => $compensation->payout_method,
            'effective_from' => $compensation->effective_from->toDateString(),
            'effective_to' => $end,
            'notes' => $compensation->notes,
        ], SaveCompensation::rules());
        app(SaveCompensation::class)->handle($engagement, $data, $user, $compensation);

        return ['kind' => 'pay', 'id' => $compensation->id, 'end_date' => $end];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function shareholding(User $user, array $item, ?int $id, string $end): array
    {
        if ($id !== null) {
            $ownership = EntityOwnership::query()->with('entity')->whereKey($id)->first();
        } else {
            $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::EntitiesManage);
            $ownerEntity = filled($item['owner_entity'] ?? null) ? Resolve::entity($user, $item['owner_entity'], Permission::EntitiesView, 'owner_entity') : null;
            $ownerPerson = filled($item['owner_person'] ?? null) ? Resolve::person($user, $item['owner_person'], Permission::PeopleView, 'owner_person') : null;
            if (($ownerEntity === null) === ($ownerPerson === null)) {
                throw new LedgerException(__('Give exactly one owner: owner_entity or owner_person.'), 'owner');
            }
            $ownership = $this->one(EntityOwnership::query()->with('entity')->where('entity_id', $entity->id)
                ->where($ownerEntity !== null ? 'owner_entity_id' : 'owner_person_id', $ownerEntity !== null ? $ownerEntity->id : $ownerPerson?->id)
                ->when(filled($item['share_class'] ?? null), fn ($q) => $q->where('share_class', (string) $item['share_class']))
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now()->toDateString())),
                __('No current shareholding of that owner: give its id.'), 'owner');
        }
        if ($ownership === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($user)->authorize(Permission::EntitiesManage->value, $ownership->entity_id);

        // Re-read under the holding lock (this item runs in a transaction) so
        // only the end date changes; SaveOwnership re-checks the 100% rule.
        HoldingLock::acquire();
        $ownership->refresh();
        app(SaveOwnership::class)->handle($ownership->entity, [
            'owner_entity_id' => $ownership->owner_entity_id,
            'owner_person_id' => $ownership->owner_person_id,
            'percentage' => $ownership->percentage,
            'share_class' => $ownership->share_class,
            'shares' => $ownership->shares,
            'effective_from' => $ownership->effective_from->toDateString(),
            'effective_to' => $end,
            'notes' => $ownership->notes,
        ], $ownership);

        return ['kind' => 'shareholding', 'id' => $ownership->id, 'end_date' => $end];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function officer(User $user, array $item, ?int $id, string $end): array
    {
        if ($id !== null) {
            $officer = EntityOfficer::query()->whereKey($id)->first();
        } else {
            $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::EntitiesManage);
            $person = Resolve::person($user, $item['person'] ?? '', Permission::PeopleView);
            $role = $this->validate($item, ['role' => ['nullable', Rule::enum(OfficerRole::class)]])['role'] ?? null;
            $officer = $this->one(EntityOfficer::query()->where('entity_id', $entity->id)->where('person_id', $person->id)
                ->when($role !== null, fn ($q) => $q->where('role', $role))
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', now()->toDateString())),
                __('No current officer role of that person: give its id.'), 'person');
        }
        if ($officer === null) {
            throw new AuthorizationException;
        }
        Gate::forUser($user)->authorize(Permission::EntitiesManage->value, $officer->entity_id);
        $officer = EntityOfficer::query()->whereKey($officer->id)->lockForUpdate()->firstOrFail();
        $this->validate(['effective_to' => $end, 'effective_from' => $officer->effective_from->toDateString()], [
            'effective_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ]);

        // A later end reopens or extends it, which may be a grant.
        DirectorAccess::check($user, $officer->entity, [
            'person_id' => $officer->person_id, 'role' => $officer->role->value,
            'effective_from' => $officer->effective_from->toDateString(), 'effective_to' => $end,
        ], $officer);

        $officer->update(['effective_to' => $end]);

        return ['kind' => 'officer', 'id' => $officer->id, 'end_date' => $end];
    }

    /**
     * The person's current (not yet ended) engagement in the entity.
     *
     * @param  array<string, mixed>  $item
     */
    private function currentEngagement(User $user, array $item, Permission $permission): Engagement
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, $permission);
        $person = Resolve::person($user, $item['person'] ?? '', Permission::PeopleView);

        return $this->one($person->engagements()->getQuery()->where('entity_id', $entity->id)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', now()->toDateString())),
            __(':name has no current engagement in :entity: give its id.', ['name' => $person->displayName(), 'entity' => $entity->code]), 'person');
    }

    /**
     * Exactly one match, or a field error.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return T
     */
    private function one(Builder $query, string $none, string $field): Model
    {
        $found = $query->limit(2)->get();
        if ($found->count() > 1) {
            throw new LedgerException(__('Several current records match: give the id.'), $field);
        }

        return $found->first() ?? throw new LedgerException($none, $field);
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(self::kinds())->required(),
            'end_date' => $schema->string()->description('Last day, YYYY-MM-DD (inclusive).')->required(),
            'id' => $schema->integer()->description('Id of the engagement, pay record, shareholding or officer role; or name it with the fields below.'),
            'entity' => $schema->string()->description('Entity code'),
            'person' => $schema->string()->description('Email, exact name or id (engagement, pay, officer)'),
            'role' => $schema->string()->enum(array_map(fn ($c) => $c->value, OfficerRole::cases()))->description('Officer role, when the person holds several'),
            'owner_entity' => $schema->string()->description('Shareholding owner entity code, or…'),
            'owner_person' => $schema->string()->description('…owner person (email, exact name or id)'),
            'share_class' => $schema->string()->description('When the owner holds several classes'),
        ];
    }
}
