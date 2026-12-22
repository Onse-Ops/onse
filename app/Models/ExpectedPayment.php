<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A date a commitment falls due and whether it was paid. Write through
 * App\Commitments\ExpectedPayments (which logs it on the commitment); what
 * an open one means today is App\Commitments\PaymentState.
 *
 * @property int $id
 * @property int $commitment_id
 * @property CarbonImmutable $due_on
 * @property string $amount
 * @property string $currency_code
 * @property string $status open | paid | skipped
 * @property CarbonImmutable|null $paid_on
 * @property string|null $note
 * @property int|null $resolved_by
 * @property CarbonImmutable|null $resolved_at
 * @property int|null $bank_import_row_id the statement line that paid it
 * @property int|null $wallet_transaction_id the transfer that paid it
 * @property int|null $invoice_id the bill or invoice it comes as
 * @property int|null $journal_entry_id the transaction recorded for it
 * @property CarbonImmutable|null $urgent_notified_at
 * @property bool $manual_only undone by a person: the matcher leaves it alone
 */
class ExpectedPayment extends Model
{
    public const OPEN = 'open';

    public const PAID = 'paid';

    public const SKIPPED = 'skipped';

    protected $fillable = ['commitment_id', 'due_on', 'amount', 'currency_code', 'status', 'paid_on', 'note', 'resolved_by', 'resolved_at', 'bank_import_row_id', 'wallet_transaction_id', 'invoice_id', 'journal_entry_id', 'manual_only'];

    protected $attributes = ['status' => self::OPEN];

    protected function casts(): array
    {
        return ['due_on' => 'immutable_date', 'paid_on' => 'immutable_date', 'resolved_at' => 'immutable_datetime', 'amount' => 'decimal:18', 'manual_only' => 'boolean', 'urgent_notified_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Commitment, $this> */
    public function commitment(): BelongsTo
    {
        return $this->belongsTo(Commitment::class);
    }

    /** @return BelongsTo<BankImportRow, $this> */
    public function bankRow(): BelongsTo
    {
        return $this->belongsTo(BankImportRow::class, 'bank_import_row_id');
    }

    /** @return BelongsTo<WalletTransaction, $this> */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** The bill or invoice it comes as, while that is still to be paid: it knows the exact amount. */
    public function openInvoice(): ?Invoice
    {
        return $this->status === self::OPEN && $this->invoice?->status === InvoiceStatus::Issued ? $this->invoice : null;
    }

    /**
     * The entry that books it already: the one recorded for it, or the
     * commitment's own draft (posted or not) of that date. Null once reversed.
     */
    public function ownEntry(): ?JournalEntry
    {
        $draft = $this->commitment->lastEntry;
        $entry = $this->journalEntry ?? ($draft !== null && $draft->date->isSameDay($this->due_on) ? $draft : null);

        return $entry?->reversedBy === null ? $entry : null;
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
