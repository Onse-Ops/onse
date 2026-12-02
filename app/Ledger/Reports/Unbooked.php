<?php

namespace App\Ledger\Reports;

use App\Crypto\Dust;
use App\Enums\JournalStatus;
use App\Ledger\Money;
use App\Models\BankImportRow;
use App\Models\Entity;
use App\Models\WalletTransaction;
use App\Pnl\PnlReport;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a period's report does not contain yet, kept apart by how real it is:
 * money that really moved (wallet transfers and bank lines still in the inbox,
 * not matched to an entry) and drafts (entries written but not posted, by
 * their P&L effect). Amounts in the report currency at the month's average
 * rate; dust (address-poisoning transfers) is left out.
 */
final class Unbooked
{
    public function __construct(private readonly PnlReport $report, private readonly Dust $dust) {}

    /**
     * @param  Collection<int, Entity>  $entities  entities of the report
     * @param  list<int>|null  $walletEntityIds  of those, where wallets may be seen (null = all)
     * @return array{movements: array{in: array<string, mixed>, out: array<string, mixed>}, net: string, drafts: array<string, mixed>, missingRates: list<string>, rates: list<array{from: string, to: string, month: string, rate: string, basis: string, days: int}>}
     */
    public function summary(Collection $entities, ?array $walletEntityIds, CarbonImmutable $from, CarbonImmutable $to, string $currency, bool $consolidate): array
    {
        $ids = array_values($entities->pluck('id')->map(fn ($id) => (int) $id)->all());
        $missing = [];
        $in = new UnbookedMovements;
        $out = new UnbookedMovements;

        $wallets = WalletTransaction::query()->pending()
            ->whereIn('direction', ['in', 'out'])
            ->whereHas('wallet', fn ($q) => $q->whereIn('entity_id', $walletEntityIds === null ? $ids : array_values(array_intersect($ids, $walletEntityIds))))
            ->where('occurred_at', '>=', $from->startOfDay())
            ->where('occurred_at', '<', $to->addDay()->startOfDay())
            ->get(['id', 'direction', 'amount', 'currency_code', 'occurred_at']);
        foreach ($wallets as $tx) {
            if ($this->dust->is($tx)) {
                continue;
            }
            $amount = BigDecimal::of($tx->amount);
            ($tx->direction === 'in' ? $in : $out)->add(true, $amount, $tx->currency_code, $this->convert($amount, $tx->currency_code, $currency, $tx->occurred_at->format('Y-m'), $missing));
        }

        $bank = BankImportRow::query()->where('status', 'pending')
            ->join('money_accounts as m', 'm.id', '=', 'bank_import_rows.money_account_id')
            ->whereIn('m.entity_id', $ids)
            ->whereDate('bank_import_rows.date', '>=', $from->toDateString())
            ->whereDate('bank_import_rows.date', '<=', $to->toDateString())
            ->get(['bank_import_rows.amount', 'bank_import_rows.date', 'm.currency_code']);
        foreach ($bank as $row) {
            $amount = BigDecimal::of($row->amount);
            if ($amount->isZero()) {
                continue;
            }
            $rowCurrency = (string) $row->getAttribute('currency_code');
            ($amount->isPositive() ? $in : $out)->add(false, $amount->abs(), $rowCurrency, $this->convert($amount->abs(), $rowCurrency, $currency, $row->date->format('Y-m'), $missing));
        }

        return [
            'movements' => ['in' => $in->toArray(), 'out' => $out->toArray()],
            'net' => Money::str($in->total->minus($out->total)),
            'drafts' => $this->drafts($ids, $from, $to, $currency, $consolidate, $missing),
            'missingRates' => array_values(array_unique($missing)),
            'rates' => $this->report->ratesUsed(),
        ];
    }

    /**
     * Drafts dated in the period (payroll drafts follow their run), by what
     * posting them would add to the P&L.
     *
     * @param  list<int>  $ids
     * @param  list<string>  $missing
     * @return array<string, mixed>
     */
    private function drafts(array $ids, CarbonImmutable $from, CarbonImmutable $to, string $currency, bool $consolidate, array &$missing): array
    {
        $base = DB::table('journal_entries as e')
            ->where('e.status', JournalStatus::Draft->value)
            ->whereIn('e.entity_id', $ids)
            ->whereDate('e.date', '>=', $from->toDateString())
            ->whereDate('e.date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('e.meta->source')->orWhere('e.meta->source', '!=', 'payroll'));

        $lines = (clone $base)
            ->join('journal_lines as l', 'l.journal_entry_id', '=', 'e.id')
            ->join('gl_accounts as a', 'a.id', '=', 'l.gl_account_id')
            ->join('entities as en', 'en.id', '=', 'e.entity_id')
            ->leftJoin('gl_accounts as p', 'p.id', '=', 'a.parent_id')
            ->whereIn('a.type', ['revenue', 'expense'])
            ->when($consolidate, fn ($q) => $q->where('a.is_intercompany', false)->whereNull('a.counterpart_entity_id')
                ->where(fn ($w) => $w->whereNull('p.id')->orWhere('p.is_intercompany', false)))
            ->get(['a.type', 'l.debit', 'l.credit', 'e.date', 'en.functional_currency as currency']);

        $income = BigDecimal::zero();
        $costs = BigDecimal::zero();
        $complete = true;
        foreach ($lines as $l) {
            $net = BigDecimal::of((string) $l->credit)->minus(BigDecimal::of((string) $l->debit));
            $converted = $this->convert($net, (string) $l->currency, $currency, substr((string) $l->date, 0, 7), $missing);
            if ($converted === null) {
                $complete = false;

                continue;
            }
            if ($l->type === 'revenue') {
                $income = $income->plus($converted);
            } else {
                $costs = $costs->minus($converted);
            }
        }

        return [
            'count' => (clone $base)->count(),
            'income' => Money::str($income),
            'costs' => Money::str($costs),
            'result' => Money::str($income->minus($costs)),
            'complete' => $complete,
        ];
    }

    /** @param list<string> $missing */
    private function convert(BigDecimal $amount, string $from, string $to, string $month, array &$missing): ?BigDecimal
    {
        $converted = $this->report->convertForMonth($amount, $from, $to, $month);
        if ($converted === null) {
            $missing[] = "{$from}/{$to} {$month}";
        }

        return $converted;
    }
}
