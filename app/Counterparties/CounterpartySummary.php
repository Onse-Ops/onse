<?php

namespace App\Counterparties;

use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\JournalStatus;
use App\Enums\Permission;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\Counterparty;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Money with one counterparty, for its page: what is open each way, what
 * is overdue, what was invoiced and billed over the last 12 months, per
 * company of ours and in total, plus their invoices and ledger lines. Only
 * companies where the viewer reads finances count. Totals are in the
 * reporting currency at today's rates; a currency without a rate is left
 * out of the totals and named in `missingRates`.
 */
final class CounterpartySummary
{
    private const METRICS = ['receivable', 'payable', 'overdueReceivable', 'overduePayable', 'invoiced12m', 'billed12m'];

    public function __construct(private readonly ExchangeRates $rates) {}

    /** @return array<string, mixed> */
    public function build(User $user, Counterparty $counterparty): array
    {
        $entityIds = $user->access()->entityIdsWith(Permission::FinanceView);
        $today = CarbonImmutable::today();
        $since = $today->subMonthsNoOverflow(12);
        $currency = Settings::reportingCurrency();

        /** @var Collection<int, Invoice> $invoices */
        $invoices = ! Modules::on(Module::Invoicing) ? new Collection : Invoice::query()->with('entity:id,code,name')
            ->where('counterparty_id', $counterparty->id)
            ->when($entityIds !== null, fn (Builder $q) => $q->whereIn('entity_id', $entityIds))
            ->orderByDesc('issue_date')->orderByDesc('id')
            ->get();

        $missing = [];
        $toReporting = function (BigDecimal $amount, string $from) use ($currency, $today, &$missing): BigDecimal {
            try {
                return $this->rates->convert($amount, $from, $currency, $today);
            } catch (MissingRateException) {
                $missing[$from] = true;

                return BigDecimal::zero();
            }
        };

        // A cancelled invoice is already left out, so the credit note that
        // cancelled it must not be deducted a second time.
        $cancelled = $invoices->filter(fn (Invoice $i) => $i->status === InvoiceStatus::Cancelled)->keyBy('id');

        /** @var array<int, array{entity: array{id: int, code: string, name: string}, receivable: BigDecimal, payable: BigDecimal, overdueReceivable: BigDecimal, overduePayable: BigDecimal, invoiced12m: BigDecimal, billed12m: BigDecimal}> $perEntity */
        $perEntity = [];
        $overdueCount = 0;
        foreach ($invoices as $invoice) {
            if ($invoice->status === InvoiceStatus::Draft || $invoice->status === InvoiceStatus::Cancelled) {
                continue;
            }
            $id = $invoice->entity_id;
            $perEntity[$id] ??= [
                'entity' => ['id' => $id, 'code' => (string) $invoice->entity->code, 'name' => (string) $invoice->entity->name],
                'receivable' => BigDecimal::zero(), 'payable' => BigDecimal::zero(),
                'overdueReceivable' => BigDecimal::zero(), 'overduePayable' => BigDecimal::zero(),
                'invoiced12m' => BigDecimal::zero(), 'billed12m' => BigDecimal::zero(),
            ];
            $sales = $invoice->kind === InvoiceKind::Sales;

            $due = $toReporting(Money::of($invoice->due()), $invoice->currency_code);
            $open = $sales ? 'receivable' : 'payable';
            $perEntity[$id][$open] = $perEntity[$id][$open]->plus($due);
            if ($invoice->isOverdue($today)) {
                $overdueCount++;
                $overdue = $sales ? 'overdueReceivable' : 'overduePayable';
                $perEntity[$id][$overdue] = $perEntity[$id][$overdue]->plus($due);
            }
            $creditsCancelled = $invoice->isCreditNote() && $cancelled->has($invoice->credit_of_id);
            if ($invoice->issue_date->gte($since) && ! $creditsCancelled) {
                // Net of tax; credit notes take back what they credit.
                $net = $toReporting(Money::of($invoice->subtotal), $invoice->currency_code);
                $period = $sales ? 'invoiced12m' : 'billed12m';
                $perEntity[$id][$period] = $invoice->isCreditNote() ? $perEntity[$id][$period]->minus($net) : $perEntity[$id][$period]->plus($net);
            }
        }

        $totals = array_fill_keys(self::METRICS, BigDecimal::zero());
        foreach ($perEntity as $row) {
            foreach (self::METRICS as $metric) {
                $totals[$metric] = $totals[$metric]->plus($row[$metric]);
            }
        }
        $str = fn (array $row) => array_map(fn ($v) => $v instanceof BigDecimal ? Money::str($v) : $v, $row);

        $ledger = $this->ledgerEntries($counterparty, $entityIds);

        return [
            'currency' => $currency,
            'totals' => $str($totals),
            'perEntity' => array_values(array_map($str, collect($perEntity)->sortBy(fn (array $r) => $r['entity']['code'])->all())),
            'missingRates' => array_keys($missing),
            // Counted over all invoices; the list below stops at 100.
            'overdueCount' => $overdueCount,
            'lastActivity' => $ledger['rows'][0]['date'] ?? null,
            'invoices' => $invoices->take(100)->map(fn (Invoice $i) => [
                'id' => $i->id,
                'kind' => $i->kind->value,
                'type' => $i->type,
                'number' => $i->number,
                'status' => $i->status->value,
                'statusLabel' => $i->status->label(),
                'overdue' => $i->isOverdue($today),
                'entity' => $i->entity->code,
                'issueDate' => $i->issue_date->toDateString(),
                'dueDate' => $i->due_date?->toDateString(),
                'currency' => $i->currency_code,
                'total' => Money::str(Money::of($i->total)),
                'due' => $i->due(),
                'url' => route('finance.invoices.show', $i),
            ])->values()->all(),
            'transactions' => $ledger['rows'],
            'transactionCount' => $ledger['count'],
            'invoiceCount' => $invoices->count(),
        ];
    }

    /**
     * Posted transactions naming the counterparty, newest first: one row per
     * entry, its size being what its lines with them debit (in the
     * company's currency), so both sides of an entry don't show twice.
     *
     * @param  list<int>|null  $entityIds
     * @return array{count: int, rows: list<array{entryId: int, date: string, entity: string, type: string, description: string, currency: string, amount: string, url: string}>}
     */
    private function ledgerEntries(Counterparty $counterparty, ?array $entityIds): array
    {
        $entries = JournalEntry::query()->with('entity:id,code,functional_currency')
            ->where('status', JournalStatus::Posted->value)
            ->whereHas('lines', fn (Builder $q) => $q->where('counterparty_id', $counterparty->id))
            ->when($entityIds !== null, fn (Builder $q) => $q->whereIn('entity_id', $entityIds));
        $count = (clone $entries)->count();
        $latest = $entries->orderByDesc('date')->orderByDesc('id')->limit(100)->get();

        $debits = JournalLine::query()->whereIn('journal_entry_id', $latest->modelKeys())->where('counterparty_id', $counterparty->id)
            ->get(['journal_entry_id', 'debit'])
            ->groupBy('journal_entry_id')
            ->map(fn (Collection $lines) => $lines->reduce(fn (BigDecimal $sum, JournalLine $l) => $sum->plus(Money::of($l->debit)), BigDecimal::zero()));

        return [
            'count' => $count,
            'rows' => array_values($latest->map(fn (JournalEntry $e) => [
                'entryId' => $e->id,
                'date' => $e->date->toDateString(),
                'entity' => (string) $e->entity->code,
                'type' => $e->type->label(),
                'description' => $e->description,
                'currency' => (string) $e->entity->functional_currency,
                'amount' => Money::str($debits->get($e->id) ?? BigDecimal::zero()),
                'url' => route('finance.transactions.show', $e->id),
            ])->all()),
        ];
    }
}
