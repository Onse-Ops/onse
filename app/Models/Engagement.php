<?php

namespace App\Models;

use App\Enums\EngagementStatus;
use App\Enums\EngagementType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A person working for an entity (employment, contract, advisory…).
 *
 * @property int $id
 * @property int $person_id
 * @property int $entity_id
 * @property EngagementType $type
 * @property string $title
 * @property string|null $department
 * @property int|null $manager_person_id
 * @property CarbonImmutable $start_date
 * @property CarbonImmutable|null $end_date
 * @property CarbonImmutable|null $probation_end
 * @property EngagementStatus $status
 * @property string|null $work_location
 * @property string $fte
 * @property string|null $notes
 * @property string|null $annual_leave_days overrides the company's policy
 * @property int|null $notice_period_days overrides the company's policy
 */
class Engagement extends Model
{
    use LogsActivity;

    protected $fillable = ['person_id', 'entity_id', 'type', 'title', 'department', 'manager_person_id', 'start_date', 'end_date', 'probation_end', 'status', 'work_location', 'fte', 'notes', 'annual_leave_days', 'notice_period_days'];

    protected $attributes = ['status' => 'active', 'fte' => '1'];

    protected function casts(): array
    {
        return [
            'type' => EngagementType::class,
            'status' => EngagementStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'probation_end' => 'date',
            'fte' => 'decimal:2',
            'annual_leave_days' => 'decimal:1',
            'notice_period_days' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('people')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'manager_person_id');
    }

    /** @return HasMany<Compensation, $this> */
    public function compensations(): HasMany
    {
        return $this->hasMany(Compensation::class)->orderByDesc('effective_from');
    }

    /** Compensation in force on a day. */
    public function compensationOn(\DateTimeInterface $day): ?Compensation
    {
        return $this->compensations()->getQuery()->reorder()->activeOn($day)->orderByDesc('effective_from')->first();
    }

    /**
     * Engagements overlapping [from, to].
     *
     * @param  Builder<Engagement>  $query
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): void
    {
        $query->whereDate('start_date', '<=', $to->format('Y-m-d'))
            ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $from->format('Y-m-d')));
    }
}
