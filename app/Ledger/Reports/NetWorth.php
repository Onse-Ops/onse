<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Ledger\Things;
use App\Models\GlAccount;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What is owned, what is owed and the difference, at the end of each month.
 *
 * Money is valued like on the accounts page: what the account holds, at the
 * rate of the day. Everything else counts as it is in the books. So the total
 * is assets minus liabilities of the trial balance (`books`), plus what
 * exchange rates did to money since it came in (`rates`).
 *
 * An account counts as owned or owed by the sign of its balance: a credit
 * card with a debt is owed. Between our own companies amounts cancel out and
 * are left out of a consolidated view.
 */
final class NetWorth
{
    public function __construct(private readonly LedgerTotals $totals, private readonly ExchangeRates $rates) {}

    /** @return array<string, mixed> */
    public function build(ReportScope $scope, int $months): array
    {
        $today = CarbonImmutable::today();
        $accounts = $this->totals->accounts($scope->ids())
            ->filter(fn (ChartAccount $a) => in_array($a->type, ['asset', 'liability'], true) && ! ($scope->consolidated && $a->ic));
        $held = GlAccount::query()->whereIn('entity_id', $scope->ids())->whereNotNull('currency_code')->pluck('currency_code', 'id');
        $currencies = $scope->entities->pluck('functional_currency', 'id');
        $sums = $this->sums($scope->ids(), $today);

        $missing = [];
        $rows = [];
        $items = [];
        /** @var array<int, array{functional: BigDecimal, native: BigDecimal}> $running */
        $running = [];
        $previous = null;
        $last = $today->startOfMonth();
        for ($month = $last->subMonths($months); $month->lte($last); $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            foreach ($sums as $i => $s) {
                if ($s->month > $key) {
                    break;
                }
                $id = (int) $s->account_id;
                $running[$id] ??= ['functional' => BigDecimal::zero(), 'native' => BigDecimal::zero()];
                $running[$id]['functional'] = $running[$id]['functional']->plus((string) $s->debit)->minus((string) $s->credit);
                $running[$id]['native'] = $running[$id]['native']->plus((string) $s->native_debit)->minus((string) $s->native_credit);
                unset($sums[$i]);
            }

            $day = $month->endOfMonth()->startOfDay()->min($today);
            $owned = $owed = $books = BigDecimal::zero();
            $complete = true;
            $items = [];
            foreach ($running as $id => $balance) {
                $account = $accounts->get($id);
                if ($account === null) {
                    continue;
                }
                $functionalCurrency = (string) $currencies[$account->entityId];
                $currency = (string) ($held[$id] ?? $functionalCurrency);
                $amount = isset($held[$id]) ? $balance['native'] : $balance['functional'];
                $value = $this->convert($amount, $currency, $scope->currency, $day, $missing);
                $book = $this->convert($balance['functional'], $functionalCurrency, $scope->currency, $day, $missing);
                if ($value === null || $book === null) {
                    $complete = false;
                }
                $books = $books->plus($book ?? BigDecimal::zero());
                if ($value?->isPositive()) {
                    $owned = $owned->plus($value);
                } elseif ($value?->isNegative()) {
                    $owed = $owed->minus($value);
                }
                if (! Money::round($amount, $currency)->isZero()) {
                    $items[] = ['account' => $account, 'amount' => $amount, 'currency' => $currency, 'value' => $value];
                }
            }
            $net = $owned->minus($owed);
            // The month before the first one shown is only there to compare with.
            if ($previous !== null) {
                $rows[] = [
                    'month' => $key,
                    'owned' => Money::str($owned),
                    'owed' => Money::str($owed),
                    'net' => Money::str($net),
                    'change' => $complete && $previous['complete'] ? Money::str($net->minus($previous['net'])) : null,
                    'books' => Money::str($books),
                    'rates' => $complete ? Money::str($net->minus($books)) : null,
                    'complete' => $complete,
                ];
            }
            $previous = ['net' => $net, 'complete' => $complete];
        }

        return [
            'currency' => $scope->currency,
            'asOf' => $today->toDateString(),
            'months' => $rows,
            'items' => $this->items($scope, $accounts, $items),
            'missingRates' => array_values(array_unique($missing)),
        ];
    }

    /**
     * Posted sums per account and month, oldest first.
     *
     * @param  list<int>  $entityIds
     * @return array<int, object{account_id: int|string, month: string, debit: string, credit: string, native_debit: string, native_credit: string}>
     */
    private function sums(array $entityIds, CarbonImmutable $to): array
    {
        $month = ReportScope::monthSql();

        /** @var array<int, object{account_id: int|string, month: string, debit: string, credit: string, native_debit: string, native_credit: string}> */
        return DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereIn('e.entity_id', $entityIds)
            ->whereIn('a.type', ['asset', 'liability'])
            ->whereDate('e.date', '<=', $to->toDateString())
            ->groupBy('l.gl_account_id', DB::raw($month))
            ->orderByRaw($month)
            ->selectRaw("l.gl_account_id as account_id, {$month} as month, sum(l.debit) as debit, sum(l.credit) as credit,
                sum(case when l.debit > 0 then l.amount else 0 end) as native_debit,
                sum(case when l.credit > 0 then l.amount else 0 end) as native_credit")
            ->get()
            ->all();
    }

    /** @param  list<string>  $missing */
    private function convert(BigDecimal $amount, string $from, string $to, CarbonImmutable $day, array &$missing): ?BigDecimal
    {
        // Nothing is nothing in any currency: no rate needed.
        if ($amount->isZero()) {
            return $amount;
        }
        try {
            return $this->rates->convert($amount, $from, $to, $day);
        } catch (MissingRateException) {
            $missing[] = "{$from}/{$to} {$day->toDateString()}";

            return null;
        }
    }

    /**
     * What today's totals are made of, largest first.
     *
     * @param  Collection<int, ChartAccount>  $accounts
     * @param  list<array{account: ChartAccount, amount: BigDecimal, currency: string, value: BigDecimal|null}>  $items
     * @return list<array<string, mixed>>
     */
    private function items(ReportScope $scope, Collection $accounts, array $items): array
    {
        $codes = $scope->entities->pluck('code', 'id');
        // The last value stated for each, and whether the books still say so on that day.
        $updated = $books = $changed = [];
        foreach (Things::updates($scope->ids())->where('status', JournalStatus::Posted)->orderBy('date')->orderBy('id')->get(['id', 'date', 'meta']) as $entry) {
            $id = (int) ($entry->meta['account_id'] ?? 0);
            $updated[$id] = $entry->date->toDateString();
            $books[$id] = (string) ($entry->meta['books'] ?? '');
        }
        foreach (array_unique($updated) as $day) {
            foreach (Things::values(array_keys($updated, $day, true), CarbonImmutable::parse($day)) as $id => $value) {
                $changed[$id] = ! $value->isEqualTo($books[$id]);
            }
        }
        usort($items, fn ($a, $b) => ($b['value'] ?? BigDecimal::zero())->abs()->compareTo(($a['value'] ?? BigDecimal::zero())->abs()));

        return array_map(function (array $i) use ($scope, $accounts, $codes, $updated, $changed) {
            $account = $i['account'];
            $kind = $accounts->get($account->topId());

            return [
                'accountId' => $account->id,
                'name' => $account->moneyName ?? $account->name,
                'kind' => $kind !== null && $kind->id !== $account->id ? $kind->name : null,
                'entityId' => $account->entityId,
                'entity' => $codes[$account->entityId] ?? '',
                'side' => $i['amount']->isPositive() ? 'owned' : 'owed',
                'value' => $i['value'] !== null ? Money::str($i['value']->abs()) : null,
                'native' => $i['currency'] !== $scope->currency ? Money::str(Money::round($i['amount']->abs(), $i['currency'])) : null,
                'currency' => $i['currency'],
                'updatedOn' => $updated[$account->id] ?? null,
                // Entries for that day or earlier came in afterwards (a late statement).
                'changedSince' => $changed[$account->id] ?? false,
            ];
        }, $items);
    }
}
