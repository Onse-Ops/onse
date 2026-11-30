<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One debit or credit. `debit`/`credit` are in the entity's functional
 * currency; `amount` (unsigned) is in `currency_code` at `rate`.
 *
 * @property int $id
 * @property int $journal_entry_id
 * @property int $line_no
 * @property int $gl_account_id
 * @property string $debit
 * @property string $credit
 * @property string $currency_code
 * @property string $amount
 * @property string $rate
 * @property int|null $counterparty_id
 * @property int|null $person_id
 * @property string|null $description
 */
class JournalLine extends Model
{
    protected $fillable = ['journal_entry_id', 'line_no', 'gl_account_id', 'debit', 'credit', 'currency_code', 'amount', 'rate', 'counterparty_id', 'person_id', 'description'];

    /**
     * Exact decimal strings on every driver (SQLite would hand back floats).
     */
    protected function casts(): array
    {
        return [
            'debit' => 'decimal:18',
            'credit' => 'decimal:18',
            'amount' => 'decimal:18',
            'rate' => 'decimal:18',
        ];
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }
}
