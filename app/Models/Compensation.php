<?php

namespace App\Models;

use App\Enums\CompensationPeriod;
use App\Models\Concerns\HasEffectivePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Effective-dated pay of an engagement. Amounts are sensitive: only
 * compensation.view (or the person themselves) may see them.
 *
 * @property int $id
 * @property int $engagement_id
 * @property string $amount
 * @property string $currency_code
 * @property CompensationPeriod $period
 * @property bool $is_gross
 * @property string $payout_method bank | crypto
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 * @property string|null $notes
 */
class Compensation extends Model
{
    use HasEffectivePeriod, LogsActivity;

    // "compensation" is uncountable to Laravel's pluralizer.
    protected $table = 'compensations';

    protected $fillable = ['engagement_id', 'amount', 'currency_code', 'period', 'is_gross', 'payout_method', 'effective_from', 'effective_to', 'notes', 'created_by'];

    protected $attributes = ['period' => 'monthly', 'is_gross' => true, 'payout_method' => 'bank'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:18',
            'period' => CompensationPeriod::class,
            'is_gross' => 'boolean',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Salary changes are audited (who changed whose pay, when, how much).
        return LogOptions::defaults()->useLogName('people')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Engagement, $this> */
    public function engagement(): BelongsTo
    {
        return $this->belongsTo(Engagement::class);
    }
}
