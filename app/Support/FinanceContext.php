<?php

namespace App\Support;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/**
 * Which entity a finance screen is about, and the option lists its forms
 * need — always limited to entities the user holds the permission in.
 */
final class FinanceContext
{
    /** @return Collection<int, Entity> */
    public static function entities(User $user, Permission $permission): Collection
    {
        return Entity::query()->accessibleBy($user, $permission)->orderBy('code')->get();
    }

    /**
     * ?entity=ID, else the header switcher, else the first allowed entity.
     */
    public static function entity(Request $request, Permission $permission): Entity
    {
        /** @var User $user */
        $user = $request->user();

        if ($request->filled('entity')) {
            $entity = Entity::query()->find($request->integer('entity'));
            abort_unless($entity && $user->can($permission->value, $entity), 403);

            return $entity;
        }

        $current = CurrentEntity::get($request);
        if ($current && $user->can($permission->value, $current)) {
            return $current;
        }

        $first = Entity::query()->accessibleBy($user, $permission)->orderBy('code')->first();
        abort_if($first === null, 403);

        return $first;
    }

    /**
     * Everything the transaction forms need, for the active entities the
     * user can post in (plus $keep: the entities a record being edited uses).
     *
     * @param  iterable<int>  $keep
     * @return array<string, mixed>
     */
    public static function formOptions(User $user, iterable $keep = []): array
    {
        $entities = Entity::query()->accessibleBy($user, Permission::FinancePost)->selectable($keep)->orderBy('code')->get();
        $ids = $entities->map(fn (Entity $e) => $e->id)->values();

        $accounts = GlAccount::query()->whereIn('entity_id', $ids)->where('is_postable', true)->where('is_active', true)
            ->orderBy('code')->get(['id', 'entity_id', 'code', 'name', 'type', 'currency_code']);

        return [
            'entities' => $entities->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'currency' => $e->functional_currency])->values(),
            'moneyAccounts' => MoneyAccount::query()->active()->whereIn('entity_id', $ids)->orderBy('name')
                ->get(['id', 'entity_id', 'name', 'type', 'currency_code'])
                ->map(fn (MoneyAccount $m) => ['id' => $m->id, 'entityId' => $m->entity_id, 'name' => $m->name, 'type' => $m->type->value, 'currency' => $m->currency_code])->values(),
            'expenseCategories' => self::categories(array_values($ids->all()), AccountType::Expense),
            'incomeCategories' => self::categories(array_values($ids->all()), AccountType::Revenue),
            'accounts' => $accounts->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'label' => $a->label(), 'type' => $a->type->value, 'currency' => $a->currency_code])->values(),
            'counterparties' => Counterparty::query()->active()->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->pluck('code'),
        ];
    }

    /**
     * @param  list<int>  $entityIds
     * @return list<array{id: int, entityId: int, label: string, type: string}>
     */
    private static function categories(array $entityIds, AccountType $type): array
    {
        return array_values(GlAccount::query()->categories($type)->whereIn('entity_id', $entityIds)->offered()->orderedForPicker()->get()
            ->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'label' => $a->label(), 'type' => $a->type->value])
            ->all());
    }
}
