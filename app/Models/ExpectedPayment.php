<?php

namespace App\Models;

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
 */
class ExpectedPayment extends Model
{
    public const OPEN = 'open';

    public const PAID = 'paid';

    public const SKIPPED = 'skipped';

    protected $fillable = ['commitment_id', 'due_on', 'amount', 'currency_code', 'status', 'paid_on', 'note', 'resolved_by', 'resolved_at'];

    protected $attributes = ['status' => self::OPEN];

    protected function casts(): array
    {
        return ['due_on' => 'immutable_date', 'paid_on' => 'immutable_date', 'resolved_at' => 'immutable_datetime', 'amount' => 'decimal:18'];
    }

    /** @return BelongsTo<Commitment, $this> */
    public function commitment(): BelongsTo
    {
        return $this->belongsTo(Commitment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
