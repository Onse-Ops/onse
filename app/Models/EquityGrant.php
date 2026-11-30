<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $equity_plan_id
 * @property int $person_id
 * @property int|null $agreement_id
 * @property string $type options | rsu | shares | phantom
 * @property int $quantity
 * @property string|null $strike_price
 * @property string|null $strike_currency
 * @property CarbonImmutable $grant_date
 * @property CarbonImmutable $vesting_start
 * @property int $cliff_months
 * @property int $total_months
 * @property int $frequency_months
 * @property string|null $acceleration
 * @property CarbonImmutable|null $cancelled_on
 * @property string|null $notes
 */
class EquityGrant extends Model
{
    use LogsActivity;

    public const TYPES = ['options', 'rsu', 'shares', 'phantom'];

    protected $fillable = [
        'equity_plan_id', 'person_id', 'agreement_id', 'type', 'quantity', 'strike_price', 'strike_currency',
        'grant_date', 'vesting_start', 'cliff_months', 'total_months', 'frequency_months', 'acceleration', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'strike_price' => 'decimal:18',
            'grant_date' => 'date',
            'vesting_start' => 'date',
            'cancelled_on' => 'date',
            'cliff_months' => 'integer',
            'total_months' => 'integer',
            'frequency_months' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('equity')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<EquityPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(EquityPlan::class, 'equity_plan_id');
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Agreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(Agreement::class);
    }

    /** @return HasMany<EquityEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(EquityEvent::class);
    }
}
