<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\Compensation;
use App\Models\User;
use App\Modules\Module;
use App\Payroll\CompensationUsage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('set-pay')]
#[Description('Record pay changes (raises, new contracts) for people already engaged by an entity. Set end_current to close the current pay in the same currency the day before the new one starts. Split pay (part in one currency, part in another) is one pay record per currency.')]
class SetPayTool extends BatchTool
{
    public function modules(): array
    {
        return [Module::Employment];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::CompensationManage);
        Gate::forUser($user)->authorize(Permission::CompensationManage->value, $entity);
        $person = Resolve::person($user, $item['person'] ?? '', Permission::PeopleView);
        $engagement = $person->engagements()->where('entity_id', $entity->id)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', now()->toDateString()))
            ->latest('start_date')->first();
        if ($engagement === null) {
            throw new LedgerException(__(':name has no current engagement in :entity (use add-engagements).', ['name' => $person->displayName(), 'entity' => $entity->code]), 'person');
        }
        $from = $this->validate($item, ['effective_from' => ['required', 'date_format:Y-m-d']])['effective_from'];
        // Locked against a payroll being approved meanwhile (this runs in the item's transaction).
        CompensationUsage::lock($engagement->id);
        if ($item['end_current'] ?? false) {
            $until = CarbonImmutable::parse($from)->subDay()->toDateString();
            // One by one through the model, so each change is in the audit log;
            // same rule as the pay form: not into a month payroll used it for.
            $currency = mb_strtoupper(trim((string) ($item['currency'] ?? $item['currency_code'] ?? '')));
            $engagement->compensations()->getQuery()->reorder()->whereNull('effective_to')->whereDate('effective_from', '<', $from)
                ->when($currency !== '', fn ($q) => $q->where('currency_code', $currency))
                ->get()->each(function (Compensation $c) use ($until) {
                    CompensationUsage::assertUpdatable($c, [
                        'amount' => $c->amount, 'currency_code' => $c->currency_code, 'period' => $c->period->value, 'is_gross' => $c->is_gross,
                        'effective_from' => $c->effective_from->toDateString(), 'effective_to' => $until,
                    ]);
                    $c->update(['effective_to' => $until]);
                });
        }

        return ['pay_id' => AddEngagementsTool::addPay($engagement, $item, $user, $this)->id, 'engagement_id' => $engagement->id];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'person' => $schema->string()->description('Email, exact name or id')->required(),
            'amount' => $schema->string()->required(),
            'currency' => $schema->string()->required(),
            'period' => $schema->string()->enum(['monthly', 'annual', 'hourly', 'daily', 'per_deliverable']),
            'is_gross' => $schema->boolean(),
            'payout_method' => $schema->string()->enum(['bank', 'crypto']),
            'effective_from' => $schema->string()->description('YYYY-MM-DD')->required(),
            'effective_to' => $schema->string(),
            'end_current' => $schema->boolean()->description('End the open pay record in the same currency the day before.'),
            'notes' => $schema->string(),
        ];
    }
}
