<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Pnl\PnlReport;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Where the money came from and where it went: owners' money, loans, what
 * people paid from their own pocket, opening balances and income on one side;
 * costs on the other; cash and crypto at the start and end, the monthly burn
 * of the last three full months and how long the cash lasts at that pace.
 *
 * Flows are converted at each month's average rate; cash at the rate of its
 * day, so the two sides need not tie exactly. Intercompany flows cancel out
 * across entities and are left out, and so are value updates (RecordValue):
 * stating what a house is worth brings no money in.
 */
final class Funding
{
    /** Liability accounts that are borrowed money (with their subaccounts). */
    private const LOAN_CODES = ['2500', '2550'];

    private const FX_KEYS = ['fx_gain_loss', 'crypto_revaluation', 'value_change'];

    public function __construct(
        private readonly LedgerTotals $totals,
        private readonly PnlReport $report,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(ReportScope $scope, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $accounts = $this->totals->accounts($scope->ids());
        $missing = [];
        [$groups, $series] = $this->flows($scope, $accounts, $from, $to, $missing);

        $out = [];
        $totals = [];
        foreach ($groups as $group => $items) {
            uasort($items, fn ($a, $b) => $b['amount']->abs()->compareTo($a['amount']->abs()));
            $total = array_reduce($items, fn (BigDecimal $s, $i) => $s->plus($i['amount']), BigDecimal::zero());
            $totals[$group] = $total;
            $out[$group] = [
                'total' => Money::str($total),
                'items' => array_values(array_map(fn ($i) => [...$i, 'amount' => Money::str($i['amount'])], array_filter($items, fn ($i) => ! $i['amount']->isZero()))),
            ];
        }

        $funding = $totals['owners']->plus($totals['loans'])->plus($totals['people'])->plus($totals['opening']);
        $spent = $totals['costs']->plus($totals['fx']);

        ksort($series);
        $monthly = [];
        foreach ($series as $month => $m) {
            $f = $m['funding'] ?? BigDecimal::zero();
            $r = $m['revenue'] ?? BigDecimal::zero();
            $c = ($m['costs'] ?? BigDecimal::zero())->plus($m['fx'] ?? BigDecimal::zero());
            $monthly[] = ['month' => $month, 'funding' => Money::str($f), 'revenue' => Money::str($r), 'costs' => Money::str($c), 'net' => Money::str($f->plus($r)->minus($c))];
        }

        $cashEnd = $this->cash($scope, $accounts, $to, $missing);
        $cashStart = $this->cash($scope, $accounts, $from->subDay(), $missing);
        [$burn, $burnFrom, $burnTo] = $this->burn($scope, $accounts, $to, $missing);
        $runway = $burn->isPositive() && $cashEnd['total']->isPositive()
            ? $cashEnd['total']->dividedBy($burn, 1, RoundingMode::Down)
            : null;

        return [
            'currency' => $scope->currency,
            'groups' => $out,
            'funding' => Money::str($funding),
            'income' => Money::str($totals['revenue']),
            'spent' => Money::str($spent),
            'net' => Money::str($funding->plus($totals['revenue'])->minus($spent)),
            'cash' => [
                'start' => Money::str($cashStart['total']),
                'end' => Money::str($cashEnd['total']),
                'accounts' => $cashEnd['accounts'],
                'complete' => $cashEnd['complete'] && $cashStart['complete'],
            ],
            'burn' => Money::str($burn),
            'burnPeriod' => ['from' => $burnFrom, 'to' => $burnTo],
            'runway' => $runway !== null ? Money::str($runway) : null,
            'monthly' => $monthly,
            'missingRates' => array_values(array_unique($missing)),
            'rates' => $this->report->ratesUsed(),
        ];
    }

    /**
     * Money from owners, lenders and people who paid from their own pocket,
     * and opening balances, over a period and the one it is compared with:
     * financing that never shows in the P&L. Item by item, positive = money in.
     *
     * @return array{groups: list<array{key: string, actual: string, prior: string, items: list<array{code: string, name: string, actual: string, prior: string}>}>, actual: string, prior: string, missingRates: list<string>}
     */
    public function financing(ReportScope $scope, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $priorFrom, CarbonImmutable $priorTo): array
    {
        $accounts = $this->totals->accounts($scope->ids());
        $missing = [];
        [$now] = $this->flows($scope, $accounts, $from, $to, $missing);
        [$before] = $this->flows($scope, $accounts, $priorFrom, $priorTo, $missing);

        $groups = [];
        $actual = $prior = BigDecimal::zero();
        foreach (['owners', 'loans', 'people', 'opening'] as $key) {
            $items = [];
            foreach ([0 => $now[$key], 1 => $before[$key]] as $side => $list) {
                foreach ($list as $k => $i) {
                    $items[$k] ??= ['code' => $i['code'], 'name' => $i['name'], 'actual' => BigDecimal::zero(), 'prior' => BigDecimal::zero()];
                    $items[$k][$side === 0 ? 'actual' : 'prior'] = $i['amount'];
                }
            }
            $items = array_filter($items, fn ($i) => ! $i['actual']->isZero() || ! $i['prior']->isZero());
            if ($items === []) {
                continue;
            }
            uasort($items, fn ($a, $b) => [$b['actual']->abs(), $b['prior']->abs()] <=> [$a['actual']->abs(), $a['prior']->abs()]);
            $a = array_reduce($items, fn (BigDecimal $c, $i) => $c->plus($i['actual']), BigDecimal::zero());
            $p = array_reduce($items, fn (BigDecimal $c, $i) => $c->plus($i['prior']), BigDecimal::zero());
            $actual = $actual->plus($a);
            $prior = $prior->plus($p);
            $groups[] = [
                'key' => $key,
                'actual' => Money::str($a),
                'prior' => Money::str($p),
                'items' => array_values(array_map(fn ($i) => [...$i, 'actual' => Money::str($i['actual']), 'prior' => Money::str($i['prior'])], $items)),
            ];
        }

        return ['groups' => $groups, 'actual' => Money::str($actual), 'prior' => Money::str($prior), 'missingRates' => array_values(array_unique($missing))];
    }

    /**
     * Posted movements of a period sorted into sources and costs, by item,
     * plus the per-month series.
     *
     * @param  Collection<int, ChartAccount>  $accounts
     * @param  list<string>  $missing
     * @return array{0: array<string, array<string, array{code: string, name: string, amount: BigDecimal}>>, 1: array<string, array<string, BigDecimal>>}
     */
    private function flows(ReportScope $scope, Collection $accounts, CarbonImmutable $from, CarbonImmutable $to, array &$missing): array
    {
        $currencies = $scope->entities->pluck('functional_currency', 'id');
        $groups = ['owners' => [], 'loans' => [], 'people' => [], 'opening' => [], 'revenue' => [], 'costs' => [], 'fx' => []];
        $series = [];

        foreach ($this->totals->monthly($scope->ids(), $from, $to, moneyOnly: true) as $sum) {
            $account = $accounts->get($sum->account_id);
            if ($account === null || ($scope->consolidated && $account->ic)) {
                continue;
            }
            $group = $this->group($account, $accounts);
            if ($group === null) {
                continue;
            }
            $net = BigDecimal::of($sum->credit)->minus(BigDecimal::of($sum->debit));
            $currency = (string) $currencies[$account->entityId];
            $value = $this->report->convertForMonth($net, $currency, $scope->currency, $sum->month);
            if ($value === null) {
                $missing[] = "{$currency}/{$scope->currency} {$sum->month}";

                continue;
            }
            // Money in reads positive; costs read positive as money out.
            if (in_array($group, ['costs', 'fx'], true)) {
                $value = $value->negated();
            }

            // Costs are broken down by their top category; sources by account (or person).
            $by = match ($group) {
                'costs' => $accounts[$account->path[min(1, count($account->path) - 1)]],
                default => $account,
            };
            $label = $group === 'people' ? ($account->person ?: $account->moneyName ?: $account->name) : $by->name;
            $k = $scope->consolidated ? $by->code.'|'.mb_strtolower($label) : 'a'.$by->id;
            $groups[$group][$k] ??= ['code' => $group === 'people' ? '' : $by->code, 'name' => $label, 'amount' => BigDecimal::zero()];
            $groups[$group][$k]['amount'] = $groups[$group][$k]['amount']->plus($value);

            $bucket = in_array($group, ['owners', 'loans', 'people', 'opening'], true) ? 'funding' : $group;
            $series[$sum->month][$bucket] = ($series[$sum->month][$bucket] ?? BigDecimal::zero())->plus($value);
        }

        return [$groups, $series];
    }

    /**
     * Which side of the picture an account's movement belongs to, or null
     * when it is neither a source nor a cost (cash itself, receivables,
     * payables and other timing).
     *
     * @param  Collection<int, ChartAccount>  $accounts
     */
    private function group(ChartAccount $account, Collection $accounts): ?string
    {
        if ($account->moneyType !== null) {
            return $account->moneyType === 'personal' ? 'people' : null;
        }

        return match ($account->type) {
            'revenue' => 'revenue',
            'expense' => in_array($account->systemKey, self::FX_KEYS, true) ? 'fx' : 'costs',
            'equity' => match ($account->systemKey) {
                'opening_balance' => 'opening',
                'retained_earnings' => null,
                default => 'owners',
            },
            'liability' => $account->under(self::LOAN_CODES, $accounts) ? 'loans' : null,
            default => null,
        };
    }

    /**
     * Cash, bank and crypto of the scope on a day (see cash()).
     *
     * @param  list<string>  $missing
     * @return array{total: BigDecimal, accounts: list<array<string, mixed>>, complete: bool}
     */
    public function cashOn(ReportScope $scope, CarbonImmutable $day, array &$missing): array
    {
        return $this->cash($scope, $this->totals->accounts($scope->ids()), $day, $missing);
    }

    /**
     * Cash, bank and crypto (not personal accounts) on a day, valued at that
     * day's rate.
     *
     * @param  Collection<int, ChartAccount>  $accounts
     * @param  list<string>  $missing
     * @return array{total: BigDecimal, accounts: list<array<string, mixed>>, complete: bool}
     */
    private function cash(ReportScope $scope, Collection $accounts, CarbonImmutable $day, array &$missing): array
    {
        $money = $accounts->filter(fn ($a) => $a->moneyType !== null && $a->moneyType !== 'personal');
        $balances = $money->isEmpty() ? collect() : DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereDate('e.date', '<=', $day->toDateString())
            ->whereIn('l.gl_account_id', $money->keys())
            ->groupBy('l.gl_account_id', 'l.currency_code')
            ->selectRaw('l.gl_account_id, l.currency_code,
                sum(case when l.debit > 0 then l.amount else 0 end) - sum(case when l.credit > 0 then l.amount else 0 end) as native')
            ->get();

        $total = BigDecimal::zero();
        $complete = true;
        $rows = [];
        foreach ($balances as $b) {
            $native = BigDecimal::of((string) $b->native);
            if ($native->isZero()) {
                continue;
            }
            $account = $accounts[(int) $b->gl_account_id];
            try {
                $value = $this->rates->convert($native, (string) $b->currency_code, $scope->currency, $day);
                $total = $total->plus($value);
            } catch (MissingRateException) {
                $value = null;
                $complete = false;
                $missing[] = "{$b->currency_code}/{$scope->currency} {$day->toDateString()}";
            }
            $rows[] = [
                'name' => $account->moneyName ?? $account->name,
                'entity' => $scope->entities->firstWhere('id', $account->entityId)?->code,
                'currency' => (string) $b->currency_code,
                'native' => Money::str(Money::round($native, (string) $b->currency_code)),
                'value' => $value !== null ? Money::str($value) : null,
            ];
        }
        usort($rows, fn ($a, $b) => BigDecimal::of($b['value'] ?? '0')->compareTo(BigDecimal::of($a['value'] ?? '0')));

        return ['total' => $total, 'accounts' => $rows, 'complete' => $complete];
    }

    /**
     * Average monthly costs over the three full months before the one $to is in
     * (or ending with it, when $to is a month's last day).
     *
     * @param  Collection<int, ChartAccount>  $accounts
     * @param  list<string>  $missing
     * @return array{0: BigDecimal, 1: string, 2: string}
     */
    private function burn(ReportScope $scope, Collection $accounts, CarbonImmutable $to, array &$missing): array
    {
        $end = $to->isLastOfMonth() ? $to : $to->startOfMonth()->subDay();
        $start = $end->startOfMonth()->subMonths(2);
        $currencies = $scope->entities->pluck('functional_currency', 'id');

        $sum = BigDecimal::zero();
        foreach ($this->totals->monthly($scope->ids(), $start, $end, moneyOnly: true) as $row) {
            $account = $accounts->get($row->account_id);
            if ($account === null || $account->type !== 'expense' || $account->moneyType !== null || ($scope->consolidated && $account->ic)
                || in_array($account->systemKey, self::FX_KEYS, true)) {
                continue;
            }
            $currency = (string) $currencies[$account->entityId];
            $value = $this->report->convertForMonth(BigDecimal::of($row->debit)->minus(BigDecimal::of($row->credit)), $currency, $scope->currency, $row->month);
            if ($value === null) {
                $missing[] = "{$currency}/{$scope->currency} {$row->month}";

                continue;
            }
            $sum = $sum->plus($value);
        }

        return [$sum->dividedBy(3, 2, RoundingMode::HalfUp), $start->toDateString(), $end->toDateString()];
    }
}
