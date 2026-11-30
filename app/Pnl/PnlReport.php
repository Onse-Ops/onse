<?php

namespace App\Pnl;

use App\Enums\JournalStatus;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\BudgetAmount;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\PnlLine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P&L from posted entries (PRD §8.3).
 *
 * Internally every amount is a *contribution to profit*: credit − debit, so
 * income is positive and costs negative. Rows are shown the way people read
 * a P&L: revenue lines as income, cost lines as positive costs, subtotals as
 * the signed result. Several entities are converted to one currency at each
 * month's average rate (ExchangeRates::monthlyAverage; the closing rate when
 * a month has too few daily rates); consolidation drops intercompany accounts.
 * Budgets convert at the same rate as the actuals of their month.
 */
final class PnlReport
{
    public const UNMAPPED = 'unmapped';

    /** @var array<string, array{rate: BigDecimal, basis: 'average'|'closing', days: int}> */
    private array $rateCache = [];

    /** @var array<string, array{from: string, to: string, month: string, rate: string, basis: string, days: int}> */
    private array $ratesUsed = [];

    /** @var list<string> */
    private array $missingRates = [];

    public function __construct(private readonly ExchangeRates $rates) {}

    /**
     * @param  Collection<int, Entity>  $entities
     * @param  BudgetVersion|true|null  $budget  a chosen version, true = each entity's own fiscal-year version, null = none
     * @return array{rows: list<array<string, mixed>>, currency: string, missingRates: list<string>, rates: list<array{from: string, to: string, month: string, rate: string, basis: string, days: int}>, unmappedAccounts: int}
     */
    public function statement(Collection $entities, CarbonImmutable $from, CarbonImmutable $to, string $currency, bool $consolidate, BudgetVersion|true|null $budget): array
    {
        $this->missingRates = [];
        $this->ratesUsed = [];
        $actual = $this->totalsByLine($this->actuals($entities, $from, $to, $consolidate), $currency);
        $budgeted = $budget !== null ? $this->totalsByLine($this->budget($budget, $entities, $from, $to), $currency) : null;
        [$priorFrom, $priorTo] = self::priorPeriod($from, $to);
        $prior = $this->totalsByLine($this->actuals($entities, $priorFrom, $priorTo, $consolidate), $currency);

        $rows = [];
        foreach ($this->rows([$actual, $budgeted ?? [], $prior]) as $row) {
            [$a, $b, $p] = $row['values'];
            $variance = $budgeted !== null ? $a->minus($b) : null;
            $rows[] = [
                ...$row['line'],
                'actual' => Money::str($a),
                'budget' => $budgeted !== null ? Money::str($b) : null,
                'prior' => Money::str($p),
                'variance' => $variance !== null ? Money::str($variance) : null,
                'variancePct' => $variance !== null && ! $b->isZero() ? (string) $variance->multipliedBy(100)->dividedBy($b->abs(), 1, RoundingMode::HalfUp)->strippedOfTrailingZeros() : null,
                'favorable' => $variance === null ? null : ($row['line']['type'] === 'expense' && $row['line']['kind'] === 'line' ? ! $variance->isPositive() : ! $variance->isNegative()),
            ];
        }

        return [
            'rows' => $rows,
            'currency' => $currency,
            'missingRates' => array_values(array_unique($this->missingRates)),
            'rates' => $this->ratesUsed(),
            'unmappedAccounts' => $this->unmappedAccountCount($entities),
        ];
    }

    /**
     * Entities as columns (reporting currency), plus eliminations and the
     * consolidated total.
     *
     * @param  Collection<int, Entity>  $entities
     * @return array{columns: list<array{id: int|string, label: string}>, rows: list<array<string, mixed>>, currency: string, missingRates: list<string>, rates: list<array{from: string, to: string, month: string, rate: string, basis: string, days: int}>}
     */
    public function matrix(Collection $entities, CarbonImmutable $from, CarbonImmutable $to, string $currency): array
    {
        $this->missingRates = [];
        $this->ratesUsed = [];
        $all = $this->actuals($entities, $from, $to, false);
        $consolidated = $this->actuals($entities, $from, $to, true);

        $series = [];
        foreach ($entities as $e) {
            $series[] = $this->totalsByLine($all->where('entity_id', $e->id), $currency);
        }
        $total = $this->totalsByLine($consolidated, $currency);
        $gross = $this->totalsByLine($all, $currency);
        $elimination = [];
        foreach (array_unique([...array_keys($gross), ...array_keys($total)]) as $k) {
            $elimination[$k] = ($total[$k] ?? BigDecimal::zero())->minus($gross[$k] ?? BigDecimal::zero());
        }
        $series[] = $elimination;
        $series[] = $total;

        $rows = [];
        foreach ($this->rows($series) as $row) {
            $rows[] = [...$row['line'], 'values' => array_map(fn (BigDecimal $v) => Money::str($v), $row['values'])];
        }

        return [
            'columns' => [
                ...$entities->map(fn (Entity $e) => ['id' => $e->id, 'label' => $e->code])->values()->all(),
                ['id' => 'elimination', 'label' => __('Eliminations')],
                ['id' => 'total', 'label' => __('Consolidated')],
            ],
            'rows' => $rows,
            'currency' => $currency,
            'missingRates' => array_values(array_unique($this->missingRates)),
            'rates' => $this->ratesUsed(),
        ];
    }

    /**
     * Monthly actual contribution per entity and line, in the entity's
     * functional currency (budget helpers).
     *
     * @param  Collection<int, Entity>  $entities
     * @return Collection<int, PnlAmount>
     */
    public function actuals(Collection $entities, CarbonImmutable $from, CarbonImmutable $to, bool $consolidate): Collection
    {
        if ($entities->isEmpty()) {
            return collect();
        }

        $month = DB::getDriverName() === 'pgsql' ? "to_char(e.date, 'YYYY-MM')" : "strftime('%Y-%m', e.date)";
        $currencies = $entities->pluck('functional_currency', 'id');

        return DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->leftJoin('gl_accounts as p', 'p.id', '=', 'a.parent_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereIn('e.entity_id', $entities->pluck('id'))
            ->whereIn('a.type', ['revenue', 'expense'])
            ->whereDate('e.date', '>=', $from->toDateString())
            ->whereDate('e.date', '<=', $to->toDateString())
            ->when($consolidate, fn ($q) => $q->where('a.is_intercompany', false)->whereNull('a.counterpart_entity_id')
                ->where(fn ($w) => $w->whereNull('p.id')->orWhere('p.is_intercompany', false)))
            ->groupBy('e.entity_id', DB::raw('coalesce(a.pnl_line_id, p.pnl_line_id)'), DB::raw($month))
            ->selectRaw("e.entity_id, coalesce(a.pnl_line_id, p.pnl_line_id) as line_id, {$month} as month, sum(l.credit) - sum(l.debit) as net")
            ->get()
            ->map(fn (object $r) => new PnlAmount(
                (int) $r->entity_id,
                $r->line_id !== null ? (int) $r->line_id : null,
                (string) $r->month,
                (string) $r->net,
                (string) $currencies[(int) $r->entity_id],
            ));
    }

    /**
     * Budget amounts as contributions (income +, cost −). With `true`, each
     * entity and month uses the version of that entity's fiscal year.
     *
     * @param  Collection<int, Entity>  $entities
     * @return Collection<int, PnlAmount>
     */
    public function budget(BudgetVersion|true $version, Collection $entities, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $types = PnlLine::query()->pluck('type', 'id');
        $currencies = $entities->pluck('functional_currency', 'id');
        $starts = $entities->pluck('fiscal_year_start_month', 'id');
        $versions = [];
        $chosen = function (BudgetAmount $b) use ($version, $starts, &$versions): bool {
            if ($version instanceof BudgetVersion) {
                return true;
            }
            $fy = self::fiscalYear((int) ($starts[$b->entity_id] ?? 1), $b->month);
            if (! array_key_exists($fy, $versions)) {
                $found = BudgetVersion::forYear($fy);
                $versions[$fy] = $found instanceof BudgetVersion ? $found->id : 0;
            }

            return $versions[$fy] === $b->budget_version_id;
        };

        return BudgetAmount::query()
            ->when($version instanceof BudgetVersion, fn ($q) => $q->where('budget_version_id', $version instanceof BudgetVersion ? $version->id : 0))
            ->whereIn('entity_id', $entities->pluck('id'))
            ->whereDate('month', '>=', $from->startOfMonth()->toDateString())
            ->whereDate('month', '<=', $to->toDateString())
            ->get()
            ->filter($chosen)
            ->map(fn (BudgetAmount $b) => new PnlAmount(
                $b->entity_id,
                $b->pnl_line_id,
                $b->month->format('Y-m'),
                Money::str(($types[$b->pnl_line_id] ?? 'expense') === 'revenue' ? Money::of($b->amount) : Money::of($b->amount)->negated()),
                (string) $currencies[$b->entity_id],
            ))->values();
    }

    /**
     * Sum contributions by line key (line id or UNMAPPED) in $currency.
     *
     * @param  Collection<int, PnlAmount>  $rows
     * @return array<int|string, BigDecimal>
     */
    public function totalsByLine(Collection $rows, string $currency): array
    {
        $totals = [];
        foreach ($rows as $r) {
            $key = $r->line_id ?? self::UNMAPPED;
            $totals[$key] = ($totals[$key] ?? BigDecimal::zero())->plus($this->convert(BigDecimal::of($r->net), $r->currency, $currency, $r->month));
        }

        return $totals;
    }

    /**
     * Walk the structure, computing subtotals, for several value series at
     * once. Unmapped amounts appear before the last subtotal (so the bottom
     * line always ties to the books).
     *
     * @param  list<array<int|string, BigDecimal>>  $series  contributions by line key
     * @return list<array{line: array<string, mixed>, values: array<int, BigDecimal>}>
     */
    public function rows(array $series): array
    {
        $lines = PnlLine::query()->ordered()->get();
        $lastSubtotal = $lines->filter->isSubtotal()->last();
        $running = array_fill(0, count($series), BigDecimal::zero());
        $out = [];

        $emit = function (array $line, array $contributions) use (&$out, &$running) {
            foreach ($contributions as $i => $c) {
                $running[$i] = $running[$i]->plus($c);
            }
            // Cost lines read as positive costs.
            $out[] = ['line' => $line, 'values' => array_map(fn (BigDecimal $c) => $line['type'] === 'expense' ? $c->negated() : $c, $contributions)];
        };

        foreach ($lines as $line) {
            if ($line->is($lastSubtotal)) {
                $unmapped = array_map(fn (array $s) => $s[self::UNMAPPED] ?? BigDecimal::zero(), $series);
                if (collect($unmapped)->contains(fn (BigDecimal $v) => ! $v->isZero())) {
                    $emit(['id' => null, 'code' => self::UNMAPPED, 'name' => __('Not mapped to a P&L line'), 'kind' => 'line', 'type' => 'revenue'], $unmapped);
                }
            }

            $meta = ['id' => $line->id, 'code' => $line->code, 'name' => $line->label(), 'kind' => $line->kind, 'type' => $line->type];
            if ($line->isSubtotal()) {
                $out[] = ['line' => $meta, 'values' => $running];

                continue;
            }
            $emit($meta, array_map(fn (array $s) => $s[$line->id] ?? BigDecimal::zero(), $series));
        }

        if ($lastSubtotal === null) {
            $unmapped = array_map(fn (array $s) => $s[self::UNMAPPED] ?? BigDecimal::zero(), $series);
            if (collect($unmapped)->contains(fn (BigDecimal $v) => ! $v->isZero())) {
                $emit(['id' => null, 'code' => self::UNMAPPED, 'name' => __('Not mapped to a P&L line'), 'kind' => 'line', 'type' => 'revenue'], $unmapped);
            }
        }

        return $out;
    }

    /**
     * The same period a year earlier. A period ending on a month end ends on
     * that month's end a year earlier (Feb 2029 → 1–29 Feb 2028).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function priorPeriod(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $priorTo = $to->subYearNoOverflow();
        if ($to->isSameDay($to->endOfMonth())) {
            $priorTo = $priorTo->endOfMonth()->startOfDay();
        }

        return [$from->subYearNoOverflow(), $priorTo];
    }

    /**
     * One amount converted like the report does (the month's average rate),
     * or null when no rate is known.
     */
    public function convertForMonth(BigDecimal $amount, string $from, string $to, string $month): ?BigDecimal
    {
        $missing = $this->missingRates;
        $converted = $this->convert($amount, $from, $to, $month);
        $failed = count($this->missingRates) > count($missing);
        $this->missingRates = $missing;

        return $failed ? null : $converted;
    }

    /** The fiscal year (named by its start year) that $month belongs to. */
    public static function fiscalYear(int $startMonth, CarbonImmutable $month): int
    {
        return $month->month >= max(1, $startMonth) ? $month->year : $month->year - 1;
    }

    /** @param Collection<int, Entity> $entities */
    public function unmappedAccountCount(Collection $entities): int
    {
        return DB::table('gl_accounts as a')
            ->leftJoin('gl_accounts as p', 'p.id', '=', 'a.parent_id')
            ->whereIn('a.entity_id', $entities->pluck('id'))
            ->whereIn('a.type', ['revenue', 'expense'])
            ->where('a.is_postable', true)
            ->whereNull('a.pnl_line_id')->whereNull('p.pnl_line_id')
            ->count();
    }

    /**
     * Every rate the last statement/matrix (or convertForMonth calls since)
     * converted with, by month then pair.
     *
     * @return list<array{from: string, to: string, month: string, rate: string, basis: string, days: int}>
     */
    public function ratesUsed(): array
    {
        $rates = $this->ratesUsed;
        ksort($rates);

        return array_values($rates);
    }

    private function convert(BigDecimal $amount, string $from, string $to, string $month): BigDecimal
    {
        if ($from === $to || $amount->isZero()) {
            return $amount;
        }

        $key = "{$from}>{$to}@{$month}";

        try {
            $rate = $this->rateCache[$key] ??= $this->rates->monthlyAverage($from, $to, CarbonImmutable::createFromFormat('Y-m-d', $month.'-01')->startOfDay());
        } catch (MissingRateException) {
            $this->missingRates[] = "{$from}/{$to} {$month}";

            return BigDecimal::zero();
        }

        $this->ratesUsed["{$month} {$from}/{$to}"] = [
            'from' => $from,
            'to' => $to,
            'month' => $month,
            'rate' => (string) $rate['rate']->toScale(6, RoundingMode::HalfUp)->strippedOfTrailingZeros(),
            'basis' => $rate['basis'],
            'days' => $rate['days'],
        ];

        return Money::round($amount->multipliedBy($rate['rate']), $to);
    }
}
