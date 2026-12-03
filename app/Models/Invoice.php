<?php

namespace App\Models;

use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Ledger\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A sales invoice, a credit note or a purchase bill (docs/invoicing.md).
 * Written only through App\Invoicing\Invoices.
 *
 * @property int $id
 * @property int $entity_id
 * @property InvoiceKind $kind
 * @property string $type invoice | credit_note
 * @property InvoiceStatus $status
 * @property string|null $number
 * @property string|null $reference the supplier's number on a bill; a PO on a sale
 * @property int|null $counterparty_id
 * @property int|null $partner_entity_id another company of the group
 * @property int|null $credit_of_id the invoice a credit note cancels
 * @property int|null $mirror_id the other side of an intercompany invoice
 * @property string $currency_code
 * @property CarbonImmutable $issue_date
 * @property CarbonImmutable|null $due_date
 * @property CarbonImmutable|null $supply_date
 * @property string|null $rate
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string $paid_total
 * @property string|null $notes
 * @property array{seller: array<string, string|null>, buyer: array<string, string|null>}|null $parties
 * @property array{accounts?: list<int>, wallets?: list<int>}|null $payment_options
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $issued_by
 * @property CarbonImmutable|null $issued_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable $created_at
 */
class Invoice extends Model
{
    use LogsActivity;

    protected $fillable = [
        'entity_id', 'kind', 'type', 'reference', 'counterparty_id', 'partner_entity_id', 'currency_code',
        'issue_date', 'due_date', 'supply_date', 'rate', 'notes', 'payment_options',
    ];

    protected $attributes = ['status' => 'draft', 'type' => 'invoice'];

    protected function casts(): array
    {
        return [
            'kind' => InvoiceKind::class,
            'status' => InvoiceStatus::class,
            'issue_date' => 'date',
            'due_date' => 'date',
            'supply_date' => 'date',
            'rate' => 'decimal:18',
            'subtotal' => 'decimal:18',
            'tax_total' => 'decimal:18',
            'total' => 'decimal:18',
            'paid_total' => 'decimal:18',
            'parties' => 'array',
            'payment_options' => 'array',
            'issued_at' => 'datetime',
            'sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')
            ->logOnly(['number', 'status', 'counterparty_id', 'partner_entity_id', 'currency_code', 'issue_date', 'due_date', 'total'])
            ->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function isCreditNote(): bool
    {
        return $this->type === 'credit_note';
    }

    public function isDraft(): bool
    {
        return $this->status === InvoiceStatus::Draft;
    }

    /** Still to pay (0 for drafts and cancelled documents). */
    public function due(): string
    {
        return $this->status === InvoiceStatus::Issued && ! $this->isCreditNote()
            ? Money::str(Money::of($this->total)->minus(Money::of($this->paid_total)))
            : '0';
    }

    public function isOverdue(?CarbonImmutable $today = null): bool
    {
        return $this->status === InvoiceStatus::Issued && ! $this->isCreditNote() && $this->due_date !== null && $this->due_date->lt(($today ?? CarbonImmutable::today()));
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<Entity, $this> */
    public function partnerEntity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'partner_entity_id');
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function creditOf(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'credit_of_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function mirror(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'mirror_id');
    }

    /** @return HasMany<Invoice, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(Invoice::class, 'credit_of_id');
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('position');
    }

    /** @return HasMany<InvoicePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('date')->orderBy('id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** Who the document is with: the counterparty or the group company. */
    public function partnerName(): string
    {
        return $this->partner_entity_id !== null
            ? (string) ($this->partnerEntity->legal_name ?? $this->partnerEntity->name ?? '')
            : (string) ($this->counterparty->name ?? '');
    }
}
