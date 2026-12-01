<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money a person paid back after a payroll payment sent them too much.
 *
 * @property int $id
 * @property int $payroll_payment_id
 * @property int $journal_entry_id
 * @property int $money_account_id
 * @property int|null $wallet_transaction_id
 * @property CarbonImmutable $date
 * @property string $amount in the payment's currency
 * @property string $functional what it cleared of the overpayment, in the entity's functional currency
 * @property int|null $created_by
 * @property CarbonImmutable|null $reversed_at
 */
class PayrollRefund extends Model
{
    protected $fillable = ['payroll_payment_id', 'journal_entry_id', 'money_account_id', 'wallet_transaction_id', 'date', 'amount', 'functional', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:18', 'functional' => 'decimal:18', 'reversed_at' => 'datetime'];
    }

    /** @return BelongsTo<PayrollPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PayrollPayment::class, 'payroll_payment_id');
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
