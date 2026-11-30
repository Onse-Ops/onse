<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\MoneyAccount;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Money-account balances from posted lines: native (account currency),
 * functional (entity books, historical rates) and reporting currency — the
 * native balance valued at the as-of rate, i.e. what it is worth today
 * (null when that rate is missing; zero balances need no rate).
 * For personal accounts the balance is what the company owes the person.
 */
final class Balances
{
    public function __construct(private readonly ExchangeRates $rates) {}

    /**
     * @param  Collection<int, MoneyAccount>  $accounts
     * @return array<int, array{native: string, functional: string, reporting: string|null}> by money-account id
     */
    public function forAccounts(Collection $accounts, CarbonImmutable $asOf, string $reportingCurrency): array
    {
        if ($accounts->isEmpty()) {
            return [];
        }

        $sums = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereDate('e.date', '<=', $asOf->toDateString())
            ->whereIn('l.gl_account_id', $accounts->pluck('gl_account_id'))
            ->groupBy('l.gl_account_id')
            ->selectRaw('l.gl_account_id,
                sum(case when l.debit > 0 then l.amount else 0 end) as native_debit,
                sum(case when l.credit > 0 then l.amount else 0 end) as native_credit,
                sum(l.debit) as debit, sum(l.credit) as credit')
            ->get()
            ->keyBy('gl_account_id');

        $out = [];
        foreach ($accounts as $account) {
            $row = $sums->get($account->gl_account_id);
            $native = BigDecimal::of((string) ($row->native_debit ?? 0))->minus((string) ($row->native_credit ?? 0));
            $functional = BigDecimal::of((string) ($row->debit ?? 0))->minus((string) ($row->credit ?? 0));

            // Liability accounts read naturally as a positive amount owed.
            if ($account->type->isLiability()) {
                $native = $native->negated();
                $functional = $functional->negated();
            }

            // A zero balance is zero in any currency: no rate needed.
            try {
                $reporting = $native->isZero() ? '0' : Money::str($this->rates->convert($native, $account->currency_code, $reportingCurrency, $asOf));
            } catch (MissingRateException) {
                $reporting = null;
            }

            $out[$account->id] = [
                'native' => Money::str(Money::round($native, $account->currency_code)),
                'functional' => Money::str($functional),
                'reporting' => $reporting,
            ];
        }

        return $out;
    }
}
