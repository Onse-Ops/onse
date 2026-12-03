<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $invoice_id
 * @property int|null $journal_entry_id
 * @property int $money_account_id
 * @property CarbonImmutable $date
 * @property string $amount of the invoice settled, in its currency
 * @property string $received in the money account's currency
 * @property string $cleared receivable/payable cleared, in the entity's functional currency
 * @property int|null $created_by
 */
class InvoicePayment extends Model
{
    protected $fillable = ['money_account_id', 'date', 'amount', 'received', 'cleared', 'created_by', 'journal_entry_id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:18', 'received' => 'decimal:18', 'cleared' => 'decimal:18'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
