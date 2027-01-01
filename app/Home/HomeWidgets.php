<?php

namespace App\Home;

use App\Commitments\PaymentCalendar;
use App\Enums\EntityStatus;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Ledger\Reports\Balances;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PnlLine;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\Module;
use App\Modules\Modules;
use App\Pnl\PnlReport;
use App\Pnl\PnlTotals;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The home screen of an edition that names its own widgets
 * (Edition::homeWidgets()). Each one checks what the viewer may see and the
 * module it needs, and is null when there is nothing to show them.
 */
final class HomeWidgets
{
    public const HAVE = 'have';

    public const MONTH = 'month';

    public const BUDGET = 'budget';

    public const DUE = 'due';

    public const TO_SORT = 'to_sort';

    /** "Due soon" looks this far. */
    public const DUE_DAYS = 14;

    /** "The usual month" is the average of up to this many finished ones. */
    private const USUAL_MONTHS = 3;

    private const FIRST_DAYS = 7;

    private const BUDGET_LINES = 5;

    public function __construct(private readonly PnlReport $pnl, private readonly Balances $balances, private readonly PaymentCalendar $calendar, private readonly ExchangeRates $rates) {}

    /**
     * @param  int|null  $entityId  only these books (the header switcher)
     * @return array<string, mixed>|null widgets in their order; null = this edition has its own dashboard
     */
    public function build(User $user, ?int $entityId): ?array
    {
        $widgets = Edition::current()->homeWidgets();
        if ($widgets === []) {
            return null;
        }
        $all = $user->access()->canAnywhere(Permission::FinanceView)
            ? Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get() : collect();
        // Books picked in the header whose money they can't see: all they can see, as on the calendar.
        $entityId = $entityId !== null && $all->contains('id', $entityId) ? $entityId : null;
        $entities = $entityId !== null ? $all->where('id', $entityId)->values() : $all;
        // As on the report: closed books are left out of a view of all of them.
        $open = $entities->count() === 1 ? $entities : $entities->reject(fn (Entity $e) => $e->status === EntityStatus::Liquidated)->values();

        $out = [];
        foreach ($widgets as $widget) {
            $out[$widget] = match ($widget) {
                self::HAVE => $entities->isNotEmpty() ? $this->have($entities) : null,
                self::MONTH => $open->isNotEmpty() ? $this->month($open) : null,
                self::BUDGET => $open->isNotEmpty() && Modules::on(Module::Budgets) && $open->every(fn (Entity $e) => $user->can(Permission::BudgetView->value, $e)) ? $this->budget($open) : null,
                self::DUE => Modules::on(Module::Commitments) && PaymentCalendar::canOpen($user) ? $this->due($user, $entityId) : null,
                // The numbers are the Inbox badges every page already has.
                self::TO_SORT => $user->access()->canAnywhere(Permission::FinancePost) ? true : null,
                default => null,
            };
        }

        return $out;
    }

    /**
     * Money in accounts today, largest first, and how it changed since the
     * end of last month. Starting balances entered this month are not part of
     * the change (that money isn't new), and an account closed this month is
     * (its money went somewhere).
     *
     * @param  Collection<int, Entity>  $entities
     * @return array<string, mixed>
     */
    private function have(Collection $entities): array
    {
        $today = CarbonImmutable::today();
        $month = $today->startOfMonth();
        $accounts = MoneyAccount::query()->with('entity:id,code')->whereIn('entity_id', $entities->pluck('id'))->where('type', '!=', 'personal')
            ->where(fn ($q) => $q->whereNull('archived_at')->orWhere('archived_at', '>=', $month))->get();
        $currency = Settings::reportingCurrency();
        $now = $this->balances->forAccounts($accounts, $today, $currency);
        $before = $this->balances->forAccounts($accounts, $month->subDay(), $currency);
        $opened = $this->openedSince($accounts, $month, $today);

        $total = BigDecimal::zero();
        $change = BigDecimal::zero();
        $incomplete = false;
        $known = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', JournalStatus::Posted->value)->whereDate('e.date', '<', $month->toDateString())
            ->whereIn('l.gl_account_id', $accounts->pluck('gl_account_id'))->exists();
        $rows = [];
        foreach ($accounts as $a) {
            $value = $now[$a->id]['reporting'];
            $was = $before[$a->id]['reporting'];
            $start = $this->worth($opened[$a->gl_account_id] ?? BigDecimal::zero(), $a->currency_code, $currency, $today);
            if ($value === null || $was === null || $start === null) {
                // Part of the change can't be told: no change rather than a wrong one.
                $known = false;
            } else {
                $change = $change->plus($value)->minus($was)->minus($start);
            }
            if ($a->archived_at !== null) {
                continue;
            }
            $rows[] = ['id' => $a->id, 'name' => $a->name, 'books' => $entities->count() > 1 ? $a->entity->code : null, 'currency' => $a->currency_code, 'native' => $now[$a->id]['native'], 'amount' => $value];
            if ($value === null) {
                $incomplete = true;
            } else {
                $total = $total->plus($value);
            }
        }
        usort($rows, fn (array $a, array $b) => BigDecimal::of($b['amount'] ?? '0')->compareTo($a['amount'] ?? '0') ?: strcmp($a['name'], $b['name']));

        return ['currency' => $currency, 'total' => Money::str($total), 'change' => $known ? Money::str($change) : null, 'incomplete' => $incomplete, 'accounts' => $rows];
    }

    /**
     * Starting balances dated in the period, in the account's currency. A
     * corrected one counts with its reversal.
     *
     * @param  Collection<int, MoneyAccount>  $accounts
     * @return array<int, BigDecimal> by GL account
     */
    private function openedSince(Collection $accounts, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $opening = JournalType::OpeningBalance->value;

        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversal_of_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->where(fn ($q) => $q->where('e.type', $opening)->orWhere('o.type', $opening))
            ->whereDate('e.date', '>=', $from->toDateString())->whereDate('e.date', '<=', $to->toDateString())
            ->whereIn('l.gl_account_id', $accounts->pluck('gl_account_id'))
            ->groupBy('l.gl_account_id')
            ->selectRaw('l.gl_account_id as gl, sum(case when l.debit > 0 then l.amount else 0 end) as debit, sum(case when l.credit > 0 then l.amount else 0 end) as credit')
            ->get()->mapWithKeys(fn (object $r) => [(int) $r->gl => BigDecimal::of((string) $r->debit)->minus((string) $r->credit)])->all();
    }

    private function worth(BigDecimal $amount, string $from, string $to, CarbonImmutable $day): ?BigDecimal
    {
        try {
            return $amount->isZero() ? $amount : $this->rates->convert($amount, $from, $to, $day);
        } catch (MissingRateException) {
            return null;
        }
    }

    /**
     * What came in and went out this month, next to the usual month: the
     * average of the last finished ones, counting from the first with records.
     *
     * @param  Collection<int, Entity>  $entities
     * @return array<string, mixed>
     */
    private function month(Collection $entities): array
    {
        $currency = Settings::reportingCurrency();
        $today = CarbonImmutable::today();
        $consolidate = $entities->count() > 1;
        $statement = $this->pnl->statement($entities, $today->startOfMonth(), $today, $currency, $consolidate, null);
        $now = PnlTotals::of($statement);
        $incomplete = $statement['missingRates'] !== [];

        $until = $today->startOfMonth()->subDay();
        $from = $this->firstFullMonth($entities, $today->startOfMonth()->subMonths(self::USUAL_MONTHS));
        $usual = null;
        if ($from !== null && $from->lessThan($today->startOfMonth())) {
            $months = (int) $from->diffInMonths($today->startOfMonth());
            $past = $this->pnl->statement($entities, $from, $until, $currency, $consolidate, null);
            $incomplete = $incomplete || $past['missingRates'] !== [];
            $totals = PnlTotals::of($past);
            $average = fn (string $v) => Money::str(Money::round(BigDecimal::of($v)->dividedBy($months, Money::SCALE, RoundingMode::HalfUp), $currency));
            $usual = ['in' => $average($totals->revenue), 'out' => $average($totals->costs), 'left' => $average($totals->net), 'months' => $months];
        }

        return ['currency' => $currency, 'in' => $now->revenue, 'out' => $now->costs, 'left' => $now->net, 'usual' => $usual, 'incomplete' => $incomplete];
    }

    /**
     * The first month, not before $earliest, with income and spending recorded
     * from its start: a family that began on the 28th has no month yet. What
     * is below the result (a change in value) is neither.
     *
     * @param  Collection<int, Entity>  $entities
     */
    private function firstFullMonth(Collection $entities, CarbonImmutable $earliest): ?CarbonImmutable
    {
        $result = PnlLine::query()->where('kind', 'subtotal')->max('position');
        $below = $result === null ? [] : PnlLine::query()->where('position', '>', $result)->pluck('id')->all();
        $first = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->where('e.status', JournalStatus::Posted->value)->whereIn('e.entity_id', $entities->pluck('id'))->whereIn('a.type', ['revenue', 'expense'])
            ->where(fn ($q) => $q->whereNull('a.pnl_line_id')->orWhereNotIn('a.pnl_line_id', $below))
            // A mistake taken back is no record of that month.
            ->whereNull('e.reversal_of_id')
            ->whereNotExists(fn ($q) => $q->from('journal_entries as r')->whereColumn('r.reversal_of_id', 'e.id')->where('r.status', JournalStatus::Posted->value))
            ->min('e.date');
        if ($first === null) {
            return null;
        }
        $day = CarbonImmutable::parse((string) $first);
        // Nothing may happen in the first days of a month that was recorded.
        $month = $day->day <= self::FIRST_DAYS ? $day->startOfMonth() : $day->startOfMonth()->addMonth();

        return $month->max($earliest);
    }

    /**
     * Spending lines closest to, or over, what was planned for this month.
     *
     * @param  Collection<int, Entity>  $entities
     * @return array<string, mixed>
     */
    private function budget(Collection $entities): array
    {
        $currency = Settings::reportingCurrency();
        $today = CarbonImmutable::today();
        $statement = $this->pnl->statement($entities, $today->startOfMonth(), $today, $currency, $entities->count() > 1, true);

        $lines = collect($statement['rows'])
            ->filter(fn (array $r) => $r['kind'] === 'line' && $r['type'] === 'expense' && $r['budget'] !== null && BigDecimal::of($r['budget'])->isPositive())
            ->map(fn (array $r) => [
                'name' => __($r['name']), 'spent' => $r['actual'], 'planned' => $r['budget'],
                'percent' => BigDecimal::of($r['actual'])->multipliedBy(100)->dividedBy($r['budget'], 0, RoundingMode::HalfUp)->toInt(),
                'over' => BigDecimal::of($r['actual'])->isGreaterThan($r['budget']),
            ])
            ->sortByDesc('percent')->values();

        return ['currency' => $currency, 'lines' => $lines->take(self::BUDGET_LINES)->all(), 'more' => max(0, $lines->count() - self::BUDGET_LINES), 'incomplete' => $statement['missingRates'] !== []];
    }

    /** @return array<string, mixed> */
    private function due(User $user, ?int $entityId): array
    {
        $calendar = $this->calendar->build($user, $entityId, self::DUE_DAYS);
        $until = CarbonImmutable::today()->addDays(self::DUE_DAYS)->toDateString();
        $row = fn (array $r) => array_intersect_key($r, array_flip(['key', 'id', 'name', 'counterparty', 'type', 'dueOn', 'amount', 'currency', 'state', 'stateLabel', 'attention']));
        $coming = array_values(array_filter($calendar['upcoming'], fn (array $r) => $r['dueOn'] <= $until && ! $r['attention'] && ! in_array($r['state'], ['paid', 'skipped'], true)));

        // "The accounts cover it" only when every payment listed was part of the check.
        $checked = array_column(array_filter($calendar['accounts'], fn (array $a) => $a['complete']), 'id');
        $paying = array_filter([...$calendar['attention'], ...$coming], fn (array $r) => $r['type'] === 'expense');

        return [
            'late' => array_map($row, $calendar['attention']),
            'coming' => array_map($row, $coming),
            'short' => array_values(array_filter($calendar['accounts'], fn (array $a) => $a['short'] !== null)),
            'checked' => $paying !== [] && array_diff(array_map(fn (array $r) => $r['accountId'] ?? 0, $paying), $checked) === [],
        ];
    }
}
