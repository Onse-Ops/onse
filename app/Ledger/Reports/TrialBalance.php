<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use App\Ledger\Money;
use App\Models\Entity;
use App\Models\GlAccount;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Debit/credit totals per account of one entity, in functional currency.
 * With $from, revenue and expense accounts show only that period's movement
 * (balance-sheet accounts always show the cumulative balance). Nothing
 * after $asOf is ever counted, even when $from lies after it.
 */
final class TrialBalance
{
    /**
     * @return array{rows: list<array<string, mixed>>, totals: array{debit: string, credit: string}, balanced: bool}
     */
    public function build(Entity $entity, CarbonImmutable $asOf, ?CarbonImmutable $from = null): array
    {
        $sums = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->where('e.entity_id', $entity->id)
            ->where('e.status', JournalStatus::Posted->value)
            ->whereDate('e.date', '<=', $asOf->toDateString())
            ->when($from, fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('a.type', ['asset', 'liability', 'equity'])
                ->orWhereDate('e.date', '>=', $from->toDateString())))
            ->groupBy('l.gl_account_id')
            ->selectRaw('l.gl_account_id, sum(l.debit) as debit, sum(l.credit) as credit')
            ->get()
            ->keyBy('gl_account_id');

        $accounts = GlAccount::query()->where('entity_id', $entity->id)->whereIn('id', $sums->keys())->orderBy('code')->get();

        $rows = [];
        $totalDebit = BigDecimal::zero();
        $totalCredit = BigDecimal::zero();

        foreach ($accounts as $account) {
            $debit = BigDecimal::of((string) $sums[$account->id]->debit);
            $credit = BigDecimal::of((string) $sums[$account->id]->credit);
            $net = $debit->minus($credit);

            // Classic TB: one balance column per account, on its net side.
            $balanceDebit = $net->isPositive() ? $net : BigDecimal::zero();
            $balanceCredit = $net->isNegative() ? $net->negated() : BigDecimal::zero();
            $totalDebit = $totalDebit->plus($balanceDebit);
            $totalCredit = $totalCredit->plus($balanceCredit);

            $rows[] = [
                'accountId' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type->value,
                'debitTurnover' => Money::str($debit),
                'creditTurnover' => Money::str($credit),
                'balanceDebit' => Money::str($balanceDebit),
                'balanceCredit' => Money::str($balanceCredit),
            ];
        }

        // P&L before `from` is not shown per account; carry it as one line on
        // retained earnings so the trial balance still ties out.
        if ($from !== null) {
            $prior = DB::table('journal_lines as l')
                ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
                ->where('e.entity_id', $entity->id)
                ->where('e.status', JournalStatus::Posted->value)
                ->whereIn('a.type', ['revenue', 'expense'])
                ->whereDate('e.date', '<', $from->toDateString())
                ->whereDate('e.date', '<=', $asOf->toDateString())
                ->selectRaw('coalesce(sum(l.debit), 0) - coalesce(sum(l.credit), 0) as net')
                ->value('net');
            $net = BigDecimal::of((string) ($prior ?? 0));

            if (! $net->isZero()) {
                $retained = GlAccount::query()->where('entity_id', $entity->id)->where('system_key', 'retained_earnings')->first();
                $balanceDebit = $net->isPositive() ? $net : BigDecimal::zero();
                $balanceCredit = $net->isNegative() ? $net->negated() : BigDecimal::zero();
                $totalDebit = $totalDebit->plus($balanceDebit);
                $totalCredit = $totalCredit->plus($balanceCredit);

                $rows[] = [
                    'accountId' => $retained?->id,
                    'code' => $retained->code ?? '',
                    'name' => __('Result before :date', ['date' => $from->toDateString()]),
                    'type' => 'equity',
                    'debitTurnover' => Money::str($balanceDebit),
                    'creditTurnover' => Money::str($balanceCredit),
                    'balanceDebit' => Money::str($balanceDebit),
                    'balanceCredit' => Money::str($balanceCredit),
                    'priorResult' => true,
                ];
            }
        }

        return [
            'rows' => $rows,
            'totals' => ['debit' => Money::str($totalDebit), 'credit' => Money::str($totalCredit)],
            'balanced' => $totalDebit->isEqualTo($totalCredit),
        ];
    }
}
