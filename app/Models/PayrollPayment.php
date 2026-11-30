<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One payment from a money account covering one or more lines (batch).
 *
 * @property int $id
 * @property int $payroll_run_id
 * @property int $journal_entry_id
 * @property int $money_account_id
 * @property int|null $wallet_transaction_id
 * @property CarbonImmutable $date
 * @property string|null $reference
 * @property int|null $created_by
 * @property CarbonImmutable|null $reversed_at
 */
class PayrollPayment extends Model
{
    protected $fillable = ['payroll_run_id', 'journal_entry_id', 'money_account_id', 'wallet_transaction_id', 'date', 'reference', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'reversed_at' => 'datetime'];
    }

    /** @return BelongsTo<PayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /** @return HasMany<PayrollPaymentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PayrollPaymentItem::class);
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

    /** @return BelongsTo<WalletTransaction, $this> */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }
}
