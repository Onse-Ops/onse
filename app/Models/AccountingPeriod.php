<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A month of one entity's books; locked months refuse postings.
 *
 * @property int $id
 * @property int $entity_id
 * @property CarbonImmutable $month
 * @property CarbonImmutable|null $locked_at
 * @property int|null $locked_by
 */
class AccountingPeriod extends Model
{
    protected $fillable = ['entity_id', 'month'];

    protected function casts(): array
    {
        return ['month' => 'date', 'locked_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }
}
