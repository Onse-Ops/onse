<?php

namespace App\Ledger\Reports;

use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\Engagement;
use App\Models\PayrollRun;
use App\Models\RecurringTemplate;
use App\Models\User;
use App\Payroll\PayrollCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * What the coming months will cost and bring in, from what is already agreed:
 * active recurring templates (each occurrence on its date) and payroll from
 * the pay records (prorated like the payroll draft). Valued at today's rate;
 * the cash line starts from today's cash, bank and crypto. Hourly, daily and
 * per-deliverable pay cannot be known in advance and is listed instead.
 * Payroll is only included where the viewer may see pay (compensation.view).
 */
final class Forecast
{
    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly PayrollCalculator $calculator,
        private readonly Funding $funding,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(ReportScope $scope, User $user, int $count, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $start = $today->startOfMonth();
        $end = $start->addMonths($count - 1)->endOfMonth()->startOfDay();
        $months = [];
        for ($m = $start; $m->lte($end); $m = $m->addMonth()) {
            $months[] = $m->format('Y-m');
        }
        $ids = $scope->ids();
        $codes = $scope->entities->pluck('code', 'id');
        $missing = [];

        /** @var array<string, BigDecimal|null> $rateCache */
        $rateCache = [];
        $convert = function (BigDecimal $amount, string $currency) use (&$rateCache, &$missing, $scope, $today): ?BigDecimal {
            if (! array_key_exists($currency, $rateCache)) {
                try {
                    $rateCache[$currency] = $this->rates->rate($currency, $scope->currency, $today);
                } catch (MissingRateException) {
                    $rateCache[$currency] = null;
                    $missing[] = "{$currency}/{$scope->currency} {$today->toDateString()}";
                }
            }
            $rate = $rateCache[$currency];

            return $rate === null ? null : Money::convert($amount, $rate, $scope->currency);
        };

        // Recurring templates: every occurrence in the horizon (overdue ones in the first month).
        $income = [];
        $recurring = [];
        $templates = RecurringTemplate::query()->with(['moneyAccount', 'category'])
            ->whereIn('entity_id', $ids)->where('is_active', true)
            ->whereDate('next_date', '<=', $end->toDateString())
            ->orderBy('description')->get();
        foreach ($templates as $t) {
            $currency = $t->moneyAccount->currency_code;
            $value = $convert(Money::of($t->amount), $currency);
            $columns = [];
            $anchor = $t->anchor_date ?? $t->next_date;
            $every = max(1, $t->every_months);
            for ($k = $t->occurrences, $d = $t->next_date; $d->lte($end); $k++, $d = $anchor->addMonthsNoOverflow($k * $every)) {
                if ($t->end_date !== null && $d->greaterThan($t->end_date)) {
                    break;
                }
                $month = $d->lessThan($start) ? $months[0] : $d->format('Y-m');
                $columns[$month] = ($columns[$month] ?? BigDecimal::zero())->plus($value ?? BigDecimal::zero());
            }
            if ($columns === []) {
                continue;
            }
            $item = [
                'label' => $t->description,
                'detail' => trim($t->category->code.' '.$t->category->name),
                'entity' => (string) ($codes[$t->entity_id] ?? ''),
                'currency' => $currency,
                'amount' => Money::str(Money::round(Money::of($t->amount), $currency)),
                'everyMonths' => $every,
                'valued' => $value !== null,
                'columns' => $columns,
            ];
            if ($t->type === 'income') {
                $income[] = $item;
            } else {
                $recurring[] = $item;
            }
        }

        // Payroll from pay records, where the viewer may see pay.
        $payEntities = [];
        $hidden = [];
        foreach ($scope->entities as $entity) {
            if ($user->can(Permission::CompensationView->value, $entity)) {
                $payEntities[] = (int) $entity->id;
            } else {
                $hidden[] = (string) $entity->code;
            }
        }
        $paidRuns = PayrollRun::query()->whereIn('entity_id', $payEntities)->where('status', PayrollStatus::Paid->value)
            ->whereDate('period', '>=', $start->toDateString())->get(['entity_id', 'period'])
            ->map(fn (PayrollRun $r) => $r->entity_id.'|'.$r->period->format('Y-m'))->flip();

        /** @var array<string, array<string, mixed>> $payroll */
        $payroll = [];
        $manual = [];
        foreach ($months as $month) {
            $monthDate = CarbonImmutable::parse($month.'-01');
            $engagements = $payEntities === [] ? collect() : PayrollCalculator::payableEngagements($monthDate)
                ->with('person')->whereIn('entity_id', $payEntities)->get();
            foreach ($engagements as $e) {
                /** @var Engagement $e */
                if ($paidRuns->has($e->entity_id.'|'.$month)) {
                    continue;
                }
                foreach ($this->calculator->forEngagement($e, $monthDate) as $row) {
                    $name = $e->person->displayName();
                    if ($row['entry_required']) {
                        $manual[$e->id] = ['name' => $name, 'title' => $e->title, 'entity' => (string) ($codes[$e->entity_id] ?? '')];
                    }
                    if ($row['base']->isZero()) {
                        continue;
                    }
                    $key = $e->id.'|'.$row['currency'];
                    $value = $convert($row['base'], $row['currency']);
                    $payroll[$key] ??= [
                        'label' => $name,
                        'detail' => $e->title,
                        'entity' => (string) ($codes[$e->entity_id] ?? ''),
                        'currency' => $row['currency'],
                        'amount' => Money::str($row['base']),
                        'everyMonths' => 1,
                        'valued' => $value !== null,
                        'columns' => [],
                    ];
                    $payroll[$key]['columns'][$month] = $value ?? BigDecimal::zero();
                }
            }
        }
        $payroll = array_values($payroll);
        usort($payroll, fn (array $a, array $b) => [$a['entity'], $a['label']] <=> [$b['entity'], $b['label']]);

        // Sections, totals and the cash line.
        $sections = [
            $this->section('income', $income, $months, $scope->currency),
            $this->section('payroll', $payroll, $months, $scope->currency),
            $this->section('recurring', $recurring, $months, $scope->currency),
        ];
        $cash = $this->funding->cashOn($scope, $today, $missing);
        $running = $cash['total'];
        $sum = fn (array $section, string $m): BigDecimal => BigDecimal::of($section['columns'][$m]);
        $in = $out = $net = $balance = [];
        $runsOut = null;
        foreach ($months as $m) {
            $i = $sum($sections[0], $m);
            $o = $sum($sections[1], $m)->plus($sum($sections[2], $m));
            $running = $running->plus($i)->minus($o);
            $in[$m] = Money::str($i);
            $out[$m] = Money::str($o);
            $net[$m] = Money::str($i->minus($o));
            $balance[$m] = Money::str($running);
            if ($runsOut === null && $running->isNegative()) {
                $runsOut = $m;
            }
        }
        $totalIn = BigDecimal::of($sections[0]['total']);
        $totalOut = BigDecimal::of($sections[1]['total'])->plus(BigDecimal::of($sections[2]['total']));

        return [
            'currency' => $scope->currency,
            'months' => $months,
            'asOf' => $today->toDateString(),
            'sections' => $sections,
            'income' => $in,
            'expenses' => $out,
            'net' => $net,
            'cash' => $balance,
            'totals' => [
                'income' => Money::str($totalIn),
                'expenses' => Money::str($totalOut),
                'net' => Money::str($totalIn->minus($totalOut)),
                'monthlyExpenses' => Money::str(Money::round($totalOut->dividedBy(count($months), Money::SCALE, RoundingMode::HalfUp), $scope->currency)),
            ],
            'cashStart' => Money::str($cash['total']),
            'cashComplete' => $cash['complete'],
            // The first month the cash would go below zero.
            'runsOut' => $runsOut,
            'manual' => array_values($manual),
            'payrollHidden' => $hidden,
            'missingRates' => array_values(array_unique($missing)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items  with columns as BigDecimal by month
     * @param  list<string>  $months
     * @return array{key: string, items: list<array<string, mixed>>, columns: array<string, string>, total: string}
     */
    private function section(string $key, array $items, array $months, string $currency): array
    {
        $totals = array_fill_keys($months, BigDecimal::zero());
        $out = [];
        foreach ($items as $item) {
            /** @var array<string, BigDecimal> $columns */
            $columns = $item['columns'];
            $cells = [];
            $total = BigDecimal::zero();
            foreach ($months as $m) {
                $v = Money::round($columns[$m] ?? BigDecimal::zero(), $currency);
                $cells[$m] = Money::str($v);
                $total = $total->plus($v);
                $totals[$m] = $totals[$m]->plus($v);
            }
            $out[] = [...$item, 'columns' => $cells, 'total' => Money::str($total)];
        }

        return [
            'key' => $key,
            'items' => $out,
            'columns' => array_map(fn (BigDecimal $v) => Money::str($v), $totals),
            'total' => Money::str(array_reduce($totals, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero())),
        ];
    }
}
