<?php

namespace App\Commitments;

use App\Enums\InvoiceStatus;
use App\Models\ExpectedPayment;
use App\Models\InvoicePayment;
use App\Modules\Module;
use App\Modules\Modules;

/** What the bank and wallet inboxes say about a line that pays an expected payment. */
final class InboxPayment
{
    /**
     * @param  'bank_import_row_id'|'wallet_transaction_id'  $column
     * @param  array<int>  $ids
     * @return array<int, array<string, mixed>> by line id
     */
    public static function forLines(string $column, array $ids): array
    {
        if (! Modules::on(Module::Commitments)) {
            return [];
        }

        return ExpectedPayment::query()->with(['commitment.lastEntry.reversedBy', 'journalEntry.reversedBy', 'invoice.payments'])->whereIn($column, $ids)->get()
            ->mapWithKeys(function (ExpectedPayment $p) use ($column) {
                $entryId = $p->invoice !== null ? self::invoiceEntryId($p) : $p->ownEntry()?->id;

                return [(int) $p->getAttribute($column) => [
                    'name' => $p->commitment->description,
                    'dueOn' => $p->due_on->toDateString(),
                    'categoryId' => $p->commitment->category_id,
                    'counterpartyId' => $p->commitment->counterparty_id,
                    // It pays this document: booking it as an expense too would count it twice.
                    'invoice' => $p->invoice !== null && $entryId === null ? ['number' => $p->invoice->number, 'url' => route('finance.invoices.show', $p->invoice)] : null,
                    // In the books already (recorded by hand, a draft, the invoice's payment): link the line to that entry.
                    'entryId' => $entryId,
                ]];
            })
            // It pays a document nobody can open now; offering to book it would count it twice.
            ->reject(fn (array $row) => $row['invoice'] !== null && ! Modules::on(Module::Invoicing))->all();
    }

    /** An invoice paid in full takes no more payments: the line is the payment it already has from this account. */
    private static function invoiceEntryId(ExpectedPayment $p): ?int
    {
        if ($p->invoice?->status !== InvoiceStatus::Paid) {
            return null;
        }
        $paid = $p->invoice->payments->filter(fn (InvoicePayment $x) => $x->money_account_id === $p->commitment->money_account_id);

        return $paid->count() === 1 ? $paid->first()?->journal_entry_id : null;
    }
}
