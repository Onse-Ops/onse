<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\User;
use App\Pnl\PnlReport;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('pnl-report')]
#[IsReadOnly]
#[Description('Profit and loss for an entity or the consolidated holding ("all"), for a month or year to date, compared with budget and the prior year. Costs are positive numbers; subtotals are signed.')]
class PnlReportTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'entity' => ['required'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'mode' => ['nullable', 'in:month,ytd'],
        ]);
        $consolidated = $data['entity'] === 'all';
        if ($consolidated) {
            if (! $user->can(Permission::ReportsConsolidated->value)) {
                throw new AuthorizationException;
            }
            $entities = Entity::query()->accessibleBy($user, Permission::FinanceView)->where('status', '!=', 'liquidated')->get();
            $currency = Settings::reportingCurrency();
            $fyStart = 1;
        } else {
            $entity = $this->entity($user, $data['entity'], Permission::FinanceView);
            $entities = collect([$entity]);
            $currency = $entity->functional_currency;
            $fyStart = max(1, (int) $entity->fiscal_year_start_month);
        }

        $to = CarbonImmutable::create((int) $data['year'], (int) $data['month'], 1)->endOfMonth()->startOfDay();
        $from = ($data['mode'] ?? 'month') === 'ytd'
            ? CarbonImmutable::create(PnlReport::fiscalYear($fyStart, $to), $fyStart, 1)->startOfDay()
            : $to->startOfMonth();
        $budgetIds = $user->access()->entityIdsWith(Permission::BudgetView);
        $withBudget = $budgetIds === null || $entities->pluck('id')->diff($budgetIds)->isEmpty();

        $statement = app(PnlReport::class)->statement($entities, $from, $to, $currency, $consolidated, $withBudget ? true : null);

        return $this->json([
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $currency, 'consolidated' => $consolidated,
            'rows' => array_map(fn (array $r) => array_intersect_key($r, array_flip(['code', 'name', 'kind', 'actual', 'budget', 'variance', 'variancePct', 'prior'])), $statement['rows']),
            'missing_rates' => $statement['missingRates'],
            'unmapped_accounts' => $statement['unmappedAccounts'],
        ]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->description('Entity id or code, or "all" for the consolidated holding.')->required(),
            'year' => $schema->integer()->required(),
            'month' => $schema->integer()->description('1–12')->required(),
            'mode' => $schema->string()->enum(['month', 'ytd']),
        ];
    }
}
