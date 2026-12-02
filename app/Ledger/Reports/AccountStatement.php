<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use App\Ledger\Money;
use App\Models\GlAccount;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Posted movements on one account between two dates, with the opening
 * balance and a running balance (functional; native too for accounts
 * restricted to one currency). Signed debit-positive.
 */
final class AccountStatement
{
    /**
     * `$corrections` false leaves out entries reversed within the period and
     * their reversals: they net to zero, so balances are unchanged.
     *
     * @return array<string, mixed>
     */
    public function build(GlAccount $account, CarbonImmutable $from, CarbonImmutable $to, bool $corrections = true): array
    {
        $hidden = $corrections ? [] : CancelledPairs::within($from, $to);

        $base = fn () => DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('l.gl_account_id', $account->id)
            ->where('e.status', JournalStatus::Posted->value);

        $opening = $base()->whereDate('e.date', '<', $from->toDateString())
            ->selectRaw('coalesce(sum(l.debit), 0) - coalesce(sum(l.credit), 0) as functional,
                coalesce(sum(case when l.debit > 0 then l.amount else -l.amount end), 0) as native')
            ->first();

        $rows = $base()
            ->whereDate('e.date', '>=', $from->toDateString())
            ->whereDate('e.date', '<=', $to->toDateString())
            ->when($hidden !== [], fn ($q) => $q->whereNotIn('e.id', $hidden))
            ->leftJoin('counterparties as c', 'c.id', '=', 'l.counterparty_id')
            ->orderBy('e.date')->orderBy('e.id')->orderBy('l.line_no')
            ->get(['e.id as entry_id', 'e.number', 'e.date', 'e.type', 'l.description', 'l.debit', 'l.credit', 'l.amount', 'l.currency_code', 'c.name as counterparty']);

        $running = BigDecimal::of((string) ($opening->functional ?? 0));
        $runningNative = BigDecimal::of((string) ($opening->native ?? 0));
        $lines = [];

        foreach ($rows as $row) {
            $debit = BigDecimal::of((string) $row->debit);
            $credit = BigDecimal::of((string) $row->credit);
            $running = $running->plus($debit)->minus($credit);
            $runningNative = $debit->isPositive() ? $runningNative->plus((string) $row->amount) : $runningNative->minus((string) $row->amount);

            $lines[] = [
                'entryId' => $row->entry_id,
                'number' => $row->number,
                'date' => CarbonImmutable::parse($row->date)->toDateString(),
                'type' => $row->type,
                'description' => $row->description,
                'counterparty' => $row->counterparty,
                'debit' => Money::str($debit),
                'credit' => Money::str($credit),
                'amount' => Money::str(BigDecimal::of((string) $row->amount)),
                'currency' => $row->currency_code,
                'balance' => Money::str($running),
                'nativeBalance' => $account->currency_code ? Money::str($runningNative) : null,
            ];
        }

        return [
            'opening' => Money::str(BigDecimal::of((string) ($opening->functional ?? 0))),
            'openingNative' => $account->currency_code ? Money::str(BigDecimal::of((string) ($opening->native ?? 0))) : null,
            'closing' => Money::str($running),
            'closingNative' => $account->currency_code ? Money::str($runningNative) : null,
            'lines' => $lines,
        ];
    }
}
