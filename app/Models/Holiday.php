<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A company's non-working day (public holiday, company day off).
 *
 * @property int $id
 * @property int $entity_id
 * @property CarbonImmutable $date
 * @property string $name
 * @property bool $recurring same day every year from `date` on
 */
class Holiday extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'date', 'name', 'recurring'];

    protected function casts(): array
    {
        return ['date' => 'date', 'recurring' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('people')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** The day it falls on in a year, or null (a one-off in another year, or before it started). */
    public function dayIn(int $year): ?CarbonImmutable
    {
        if (! $this->recurring) {
            return $this->date->year === $year ? $this->date : null;
        }
        if ($year < $this->date->year) {
            return null;
        }
        // 29 February: the 28th in other years.
        $day = min($this->date->day, CarbonImmutable::create($year, $this->date->month, 1)->daysInMonth);

        return CarbonImmutable::create($year, $this->date->month, $day);
    }
}
