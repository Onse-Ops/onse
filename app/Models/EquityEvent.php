<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Exercise or cancellation of a grant (append-only).
 *
 * @property int $id
 * @property int $equity_grant_id
 * @property string $type exercise | cancel
 * @property CarbonImmutable $date
 * @property int $quantity
 * @property string|null $notes
 * @property int|null $created_by
 */
class EquityEvent extends Model
{
    protected $fillable = ['equity_grant_id', 'type', 'date', 'quantity', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'quantity' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Equity events are append-only.'));
        static::deleting(fn () => throw new \LogicException('Equity events are append-only.'));
    }

    /** @return BelongsTo<EquityGrant, $this> */
    public function grant(): BelongsTo
    {
        return $this->belongsTo(EquityGrant::class, 'equity_grant_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
