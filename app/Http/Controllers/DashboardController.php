<?php

namespace App\Http\Controllers;

use App\Enums\AgreementStatus;
use App\Enums\EntityStatus;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Ledger\Money;
use App\Ledger\Reports\Balances;
use App\Models\Agreement;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Pnl\PnlReport;
use App\Support\CurrentEntity;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home (PRD §8.4): every widget is limited to what the viewer may see.
 */
class DashboardController extends Controller
{
    public function __construct(private readonly PnlReport $pnl) {}

    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $access = $user->access();
        $financeEntities = $access->canAnywhere(Permission::FinanceView) ? Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get() : collect();
        // The header switcher narrows the finance widgets, like the money
        // accounts screen and the P&L do.
        $current = CurrentEntity::id($request);
        $picked = $current !== null ? $financeEntities->where('id', $current)->values() : collect();
        if ($picked->isNotEmpty()) {
            $financeEntities = $picked;
        }
        // Cash keeps liquidated entities (their money is still real, as on the
        // money accounts screen); the P&L uses the same entities as the
        // consolidated P&L, which leaves liquidated ones out.
        $pnlEntities = $picked->isNotEmpty() ? $picked : $financeEntities->reject(fn (Entity $e) => $e->status === EntityStatus::Liquidated)->values();
        $cash = $financeEntities->isNotEmpty() ? $this->cash($financeEntities) : null;

        return Inertia::render('dashboard', [
            'myRoles' => $user->roleAssignments()->with(['role', 'entity'])->get()
                ->map(fn (RoleAssignment $a) => [
                    'role' => $a->role->label,
                    'entity' => $a->entity?->code,
                    'source' => $a->source->value,
                ]),
            'cash' => $cash,
            'pnl' => $pnlEntities->isNotEmpty() ? $this->pnlSummary($user, $pnlEntities, $cash, $picked->isEmpty()) : null,
            'tasks' => $this->tasks($user),
            'stats' => [
                'entities' => $access->canAnywhere(Permission::EntitiesView)
                    ? Entity::query()->accessibleBy($user, Permission::EntitiesView)->count()
                    : null,
                'users' => $access->can(Permission::UsersManage) ? User::query()->humans()->where('is_active', true)->count() : null,
            ],
        ]);
    }

    /**
     * Cash and crypto in the reporting currency, by entity and by currency
     * (personal accounts are owed money, not cash).
     *
     * @param  Collection<int, Entity>  $entities
     * @return array{total: string, currency: string, accounts: int, incomplete: bool, byEntity: list<array{code: string, amount: string}>, byCurrency: list<array{currency: string, native: string, amount: string|null}>}
     */
    private function cash(Collection $entities): array
    {
        $accounts = MoneyAccount::query()->active()->with('entity')->whereIn('entity_id', $entities->pluck('id'))->where('type', '!=', 'personal')->get();
        $currency = Settings::reportingCurrency();
        $balances = app(Balances::class)->forAccounts($accounts, CarbonImmutable::today(), $currency);

        $total = BigDecimal::zero();
        $incomplete = false;
        $byEntity = [];
        $byCurrency = [];
        foreach ($accounts as $a) {
            $row = $balances[$a->id] ?? null;
            if ($row === null) {
                continue;
            }
            $byCurrency[$a->currency_code] ??= ['native' => BigDecimal::zero(), 'amount' => BigDecimal::zero(), 'missing' => false];
            $byCurrency[$a->currency_code]['native'] = $byCurrency[$a->currency_code]['native']->plus($row['native']);
            if ($row['reporting'] === null) {
                $incomplete = true;
                $byCurrency[$a->currency_code]['missing'] = true;

                continue;
            }
            $total = $total->plus($row['reporting']);
            $byEntity[$a->entity->code] = ($byEntity[$a->entity->code] ?? BigDecimal::zero())->plus($row['reporting']);
            $byCurrency[$a->currency_code]['amount'] = $byCurrency[$a->currency_code]['amount']->plus($row['reporting']);
        }
        ksort($byEntity);
        ksort($byCurrency);

        return [
            'total' => Money::str($total),
            'currency' => $currency,
            'accounts' => $accounts->count(),
            'incomplete' => $incomplete,
            'byEntity' => array_map(fn (string $code, BigDecimal $v) => ['code' => $code, 'amount' => Money::str($v)], array_keys($byEntity), array_values($byEntity)),
            'byCurrency' => array_map(fn (string $c, array $v) => ['currency' => $c, 'native' => Money::str($v['native']), 'amount' => $v['missing'] ? null : Money::str($v['amount'])], array_keys($byCurrency), array_values($byCurrency)),
        ];
    }

    /**
     * MTD / YTD revenue, costs and net vs budget, plus burn and runway, in
     * the reporting currency (intercompany eliminated for holding viewers).
     *
     * Year to date follows the entity's fiscal year when one entity is shown,
     * else the calendar year. Amounts not mapped to a P&L line count as
     * revenue or costs by their sign, so revenue − costs = net.
     *
     * @param  Collection<int, Entity>  $entities
     * @param  array<string, mixed>|null  $cash
     * @return array<string, mixed>
     */
    private function pnlSummary(User $user, Collection $entities, ?array $cash, bool $allEntities): array
    {
        $currency = Settings::reportingCurrency();
        // Adding up several entities without dropping intercompany would count
        // the same money twice; one entity on its own keeps it (as on the P&L).
        $consolidate = $allEntities && $entities->count() > 1;
        $today = CarbonImmutable::today();
        // Budget figures only when the viewer may see the budget of every entity shown.
        $budgetIds = $user->access()->entityIdsWith(Permission::BudgetView);
        $budget = $budgetIds === null || $entities->pluck('id')->diff($budgetIds)->isEmpty() ? true : null;
        $incomplete = false;

        $summary = function (CarbonImmutable $from) use ($entities, $today, $currency, $consolidate, $budget, &$incomplete) {
            $statement = $this->pnl->statement($entities, $from, $today, $currency, $consolidate, $budget);
            $incomplete = $incomplete || $statement['missingRates'] !== [];
            // Up to the result: a line below it (a change in value) is not in the net.
            $rows = collect($statement['rows'])->values();
            $result = $rows->where('kind', 'subtotal')->keys()->last();
            $lines = ($result === null ? $rows : $rows->take($result))->where('kind', 'line');
            $sum = fn (string $type) => $lines->where('type', $type)->where('code', '!=', PnlReport::UNMAPPED)
                ->reduce(fn (BigDecimal $c, array $r) => $c->plus((string) $r['actual']), BigDecimal::zero());
            $revenue = $sum('revenue');
            $costs = $sum('expense');
            // The unmapped row is a contribution (income +, cost −).
            $unmapped = BigDecimal::of((string) ($lines->firstWhere('code', PnlReport::UNMAPPED)['actual'] ?? '0'));
            if ($unmapped->isPositive()) {
                $revenue = $revenue->plus($unmapped);
            } else {
                $costs = $costs->minus($unmapped);
            }
            $net = $result === null ? null : $rows[$result];

            return [
                'from' => $from->toDateString(),
                'revenue' => Money::str($revenue),
                'costs' => Money::str($costs),
                'net' => $net['actual'] ?? '0',
                'budgetNet' => $budget ? ($net['budget'] ?? null) : null,
                'unmapped' => ! $unmapped->isZero(),
            ];
        };

        // Burn: average monthly loss over the last three full months.
        $from = $today->startOfMonth()->subMonths(3);
        $trailing = $this->pnl->statement($entities, $from, $today->startOfMonth()->subDay(), $currency, $consolidate, null);
        $incomplete = $incomplete || $trailing['missingRates'] !== [];
        $rows = $trailing['rows'];
        $net3 = BigDecimal::of((string) (collect($rows)->where('kind', 'subtotal')->last()['actual'] ?? '0'));
        $burn = $net3->isNegative() ? $net3->negated()->dividedBy(3, 2, RoundingMode::HalfUp) : BigDecimal::zero();
        $runway = $burn->isPositive() && $cash !== null ? (string) BigDecimal::of($cash['total'])->dividedBy($burn, 1, RoundingMode::Down) : null;

        // Year to date: one entity → its fiscal year; several → calendar year.
        $single = $entities->count() === 1 ? $entities->first() : null;
        $fyStart = $single !== null ? max(1, min(12, (int) $single->fiscal_year_start_month)) : 1;
        $ytdFrom = CarbonImmutable::create($today->month >= $fyStart ? $today->year : $today->year - 1, $fyStart, 1)->startOfDay();
        $ytdBasis = $single !== null ? 'fiscal' : 'calendar';
        if ($entities->every(fn (Entity $e) => max(1, (int) $e->fiscal_year_start_month) === 1)) {
            $ytdBasis = 'both'; // every fiscal year is the calendar year
        }

        return [
            'currency' => $currency,
            'consolidated' => $consolidate,
            'mtd' => $summary($today->startOfMonth()),
            'ytd' => $summary($ytdFrom),
            'ytdBasis' => $ytdBasis,
            'incomplete' => $incomplete,
            'burn' => Money::str($burn),
            'runwayMonths' => $runway,
        ];
    }

    /** @return array<string, mixed> */
    private function tasks(User $user): array
    {
        $access = $user->access();
        $tasks = [];

        if ($access->canAnywhere(Permission::PayrollView)) {
            $ids = Entity::query()->accessibleBy($user, Permission::PayrollView)->pluck('id');
            $due = [];
            foreach (PayrollLine::query()->with('paymentItems.payment')->whereHas('run', fn ($q) => $q->whereIn('entity_id', $ids)->where('status', PayrollStatus::Approved->value))->get() as $l) {
                $paid = $l->paymentItems->filter(fn ($i) => $i->payment->reversed_at === null)->reduce(fn (BigDecimal $c, $i) => $c->plus((string) $i->settled), BigDecimal::zero());
                $due[$l->currency_code] = ($due[$l->currency_code] ?? BigDecimal::zero())->plus($l->net()->minus($paid));
            }
            $tasks['payrollDue'] = collect($due)->filter(fn (BigDecimal $v) => $v->isPositive())->map(fn (BigDecimal $v, string $c) => ['currency' => $c, 'amount' => Money::str($v)])->values();
            $tasks['payrollToApprove'] = PayrollRun::query()->whereIn('entity_id', $ids)->where('status', PayrollStatus::Submitted->value)->count();
        }
        if ($access->canAnywhere(Permission::AgreementsManage)) {
            $ids = Entity::query()->accessibleBy($user, Permission::AgreementsManage)->pluck('id');
            $tasks['awaitingSignature'] = Agreement::query()->whereIn('entity_id', $ids)->whereIn('status', [AgreementStatus::Sent->value, AgreementStatus::PartiallySigned->value])->count();
            $tasks['expiringSoon'] = Agreement::query()->whereIn('entity_id', $ids)->where('status', AgreementStatus::Signed->value)
                ->whereDate('expiry_date', '>=', now()->toDateString())->whereDate('expiry_date', '<=', now()->addDays(30)->toDateString())->count();
        }
        if ($access->canAnywhere(Permission::WalletsView)) {
            $ids = Entity::query()->accessibleBy($user, Permission::WalletsView)->pluck('id');
            $tasks['walletInbox'] = WalletTransaction::query()->where('status', WalletTransaction::PENDING)->whereHas('wallet', fn ($q) => $q->whereIn('entity_id', $ids))->count();
        }

        return $tasks;
    }
}
