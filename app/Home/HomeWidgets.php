<?php

namespace App\Home;

use App\Commitments\PaymentCalendar;
use App\Enums\EntityStatus;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\Money;
use App\Ledger\Reports\Balances;
use App\Models\Entity;
use App\Models\MoneyAccount;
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

    private const BUDGET_LINES = 5;

    public function __construct(private readonly PnlReport $pnl, private readonly Balances $balances, private readonly PaymentCalendar $calendar) {}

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
        $entities = $entityId !== null && $all->contains('id', $entityId) ? $all->where('id', $entityId)->values() : $all;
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
     * end of last month. An account whose starting balance was entered this
     * month is left out of the change: its money isn't new.
     *
     * @param  Collection<int, Entity>  $entities
     * @return array<string, mixed>
     */
    private function have(Collection $entities): array
    {
        $accounts = MoneyAccount::query()->active()->with('entity:id,code')->whereIn('entity_id', $entities->pluck('id'))->where('type', '!=', 'personal')->get();
        $currency = Settings::reportingCurrency();
        $today = CarbonImmutable::today();
        $now = $this->balances->forAccounts($accounts, $today, $currency);
        $before = $this->balances->forAccounts($accounts, $today->startOfMonth()->subDay(), $currency);
        $started = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', JournalStatus::Posted->value)->where('e.type', JournalType::OpeningBalance->value)
            ->whereDate('e.date', '>=', $today->startOfMonth()->toDateString())
            ->whereIn('l.gl_account_id', $accounts->pluck('gl_account_id'))->distinct()->pluck('l.gl_account_id')->all();

        $total = BigDecimal::zero();
        $change = BigDecimal::zero();
        $incomplete = false;
        $known = false;
        $rows = [];
        foreach ($accounts as $a) {
            $value = $now[$a->id]['reporting'];
            $was = $before[$a->id]['reporting'];
            $rows[] = ['id' => $a->id, 'name' => $a->name, 'books' => $entities->count() > 1 ? $a->entity->code : null, 'currency' => $a->currency_code, 'native' => $now[$a->id]['native'], 'amount' => $value];
            if ($value === null) {
                $incomplete = true;

                continue;
            }
            $total = $total->plus($value);
            if ($was !== null && ! in_array($a->gl_account_id, $started, false)) {
                $change = $change->plus($value)->minus($was);
                $known = true;
            }
        }
        usort($rows, fn (array $a, array $b) => BigDecimal::of($b['amount'] ?? '0')->compareTo($a['amount'] ?? '0') ?: strcmp($a['name'], $b['name']));

        return ['currency' => $currency, 'total' => Money::str($total), 'change' => $known ? Money::str($change) : null, 'incomplete' => $incomplete, 'accounts' => $rows];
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
        $from = $today->startOfMonth()->subMonths(self::USUAL_MONTHS);
        $first = $this->pnl->actuals($entities, $from, $until, $consolidate)->pluck('month')->min();
        $usual = null;
        if ($first !== null) {
            $from = CarbonImmutable::createFromFormat('!Y-m', $first);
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

        return [
            'late' => array_map($row, $calendar['attention']),
            'coming' => array_map($row, array_values(array_filter($calendar['upcoming'], fn (array $r) => $r['dueOn'] <= $until && ! $r['attention'] && ! in_array($r['state'], ['paid', 'skipped'], true)))),
            'short' => array_values(array_filter($calendar['accounts'], fn (array $a) => $a['short'] !== null)),
            'checked' => $calendar['accounts'] !== [] && ! in_array(false, array_column($calendar['accounts'], 'complete'), true),
        ];
    }
}
