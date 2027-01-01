<?php

namespace App\Mcp\Tools;

use App\Enums\CompensationPeriod;
use App\Enums\EngagementStatus;
use App\Enums\EngagementType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\Person;
use App\Models\User;
use App\Modules\Module;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add-engagements')]
#[Description('Record who works for which entity (employment, contractor, advisor, director…) with optional pay — e.g. from an HR roster or contracts. A person not yet in the directory is created from person_name + person_email. Safe to re-run: an engagement with the same entity, type and start date is updated, and identical pay is skipped.')]
class AddEngagementsTool extends BatchTool
{
    public function modules(): array
    {
        return [Module::Employment];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::PeopleManage);
        Gate::forUser($user)->authorize(Permission::PeopleManage->value, $entity);

        $created = false;
        try {
            $person = Resolve::person($user, $item['person'] ?? ($item['person_email'] ?? ''), Permission::PeopleView);
        } catch (LedgerException $e) {
            if (blank($item['person_name'] ?? null)) {
                throw $e;
            }
            $person = Person::query()->create($this->validate(['legal_name' => $item['person_name'], 'email' => isset($item['person_email']) ? mb_strtolower((string) $item['person_email']) : null], [
                'legal_name' => ['required', 'string', 'max:255'],
                'email' => ['nullable', 'email', 'max:255', Rule::unique('persons', 'email')],
            ]));
            $created = true;
        }

        $data = $this->validate([...$item, 'status' => $item['status'] ?? 'active', 'fte' => $item['fte'] ?? 1], [
            'type' => ['required', Rule::enum(EngagementType::class)],
            'title' => ['required', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'probation_end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'status' => ['required', Rule::enum(EngagementStatus::class)],
            'work_location' => ['nullable', 'string', 'max:255'],
            'fte' => ['required', 'numeric', 'gt:0', 'max:1'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        // Re-running the same roster (an agent retry) must not duplicate people's
        // jobs: same entity, type and start date = the same engagement.
        $engagement = $person->engagements()->where('entity_id', $entity->id)->where('type', $data['type'])->whereDate('start_date', $data['start_date'])->first();
        // Same rule as the form: an ended engagement needs its last day
        // (payroll prorates to it), also once merged with what is stored.
        $status = $engagement !== null && ! array_key_exists('status', $item) ? $engagement->status->value : $data['status'];
        $endDate = $engagement !== null && ! array_key_exists('end_date', $item) ? $engagement->end_date : ($data['end_date'] ?? null);
        if ($status === EngagementStatus::Ended->value && blank($endDate)) {
            throw ValidationException::withMessages(['end_date' => __('Enter the last day of an ended engagement.')]);
        }
        if ($engagement === null) {
            $engagement = $person->engagements()->create([...$data, 'entity_id' => $entity->id]);
            $action = 'created';
        } else {
            // Only what the roster states; defaults (status, fte) never overwrite.
            $engagement->fill(array_intersect_key($data, array_flip(['title', 'department', 'end_date', 'probation_end', 'status', 'work_location', 'fte', 'notes']), $item));
            $action = $engagement->isDirty() ? 'updated' : 'existing';
            $engagement->save();
        }

        $payId = null;
        $payAction = null;
        if (is_array($item['pay'] ?? null)) {
            Gate::forUser($user)->authorize(Permission::CompensationManage->value, $entity);
            $pay = self::addPay($engagement, $item['pay'], $user, $this);
            [$payId, $payAction] = [$pay->id, $pay->wasRecentlyCreated ? 'created' : 'existing'];
        }

        return ['engagement_id' => $engagement->id, 'action' => $action, 'person_id' => $person->id, 'person_created' => $created, 'pay_id' => $payId, 'pay_action' => $payAction];
    }

    /**
     * Same rules as the pay form (no overlapping periods).
     *
     * @param  array<string, mixed>  $pay
     */
    public static function addPay(Engagement $engagement, array $pay, User $user, BatchTool $tool): Compensation
    {
        $data = $tool->validate([
            ...$pay,
            'currency_code' => mb_strtoupper((string) ($pay['currency'] ?? $pay['currency_code'] ?? '')),
            'period' => $pay['period'] ?? 'monthly',
            'is_gross' => $pay['is_gross'] ?? true,
            'payout_method' => $pay['payout_method'] ?? 'bank',
            'effective_from' => $pay['effective_from'] ?? $engagement->start_date->toDateString(),
        ], [
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'period' => ['required', Rule::enum(CompensationPeriod::class)],
            'is_gross' => ['required', 'boolean'],
            'payout_method' => ['required', Rule::in(['bank', 'crypto'])],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // The same pay again (a retried import) is not a new period.
        $same = $engagement->compensations()->getQuery()->reorder()
            ->where('currency_code', $data['currency_code'])->where('period', $data['period'])
            ->whereDate('effective_from', $data['effective_from'])->get()
            ->first(fn (Compensation $c) => BigDecimal::of($c->amount)->isEqualTo(BigDecimal::of((string) $data['amount'])));
        if ($same !== null) {
            return $same;
        }

        $to = $data['effective_to'] ?? '9999-12-31';
        if ($engagement->compensations()->getQuery()->reorder()->where('currency_code', $data['currency_code'])->whereDate('effective_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $data['effective_from']))->exists()) {
            throw ValidationException::withMessages(['pay.effective_from' => __('This overlaps another :currency pay period. End the current one first.', ['currency' => $data['currency_code']])]);
        }

        return $engagement->compensations()->create([...$data, 'created_by' => $user->id]);
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('Entity code')->required(),
            'person' => $schema->string()->description('Email, exact name or id of someone in the directory'),
            'person_name' => $schema->string()->description('Legal name, to create the person when not found'),
            'person_email' => $schema->string(),
            'type' => $schema->string()->enum(array_map(fn ($c) => $c->value, EngagementType::cases()))->required(),
            'title' => $schema->string()->required(),
            'department' => $schema->string(),
            'start_date' => $schema->string()->description('YYYY-MM-DD')->required(),
            'end_date' => $schema->string(),
            'probation_end' => $schema->string(),
            'status' => $schema->string()->enum(array_map(fn ($c) => $c->value, EngagementStatus::cases())),
            'work_location' => $schema->string(),
            'fte' => $schema->number(),
            'notes' => $schema->string(),
            'pay' => $schema->object([
                'amount' => $schema->string()->required(),
                'currency' => $schema->string()->required(),
                'period' => $schema->string()->enum(array_map(fn ($c) => $c->value, CompensationPeriod::cases())),
                'is_gross' => $schema->boolean(),
                'payout_method' => $schema->string()->enum(['bank', 'crypto']),
                'effective_from' => $schema->string(),
            ])->description('Optional pay (needs compensation.manage).'),
        ];
    }
}
