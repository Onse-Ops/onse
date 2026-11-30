<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $payroll_payment_id
 * @property int $payroll_line_id
 * @property string $paid in the money account's currency
 * @property string $settled in the line's currency
 * @property string $functional payable cleared, functional currency
 */
class PayrollPaymentItem extends Model
{
    protected $fillable = ['payroll_payment_id', 'payroll_line_id', 'paid', 'settled', 'functional'];

    protected function casts(): array
    {
        return ['paid' => 'decimal:18', 'settled' => 'decimal:18', 'functional' => 'decimal:18'];
    }

    /** @return BelongsTo<PayrollPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PayrollPayment::class, 'payroll_payment_id');
    }

    /** @return BelongsTo<PayrollLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class, 'payroll_line_id');
    }
}
