<?php

namespace App\Models;

use App\Enums\TimeOffStatus;
use App\Enums\TimeOffType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Time off a person asked for (or HR recorded) in one company. Written only
 * through App\People\TimeOff\TimeOff.
 *
 * @property int $id
 * @property int $person_id
 * @property int $entity_id
 * @property TimeOffType $type
 * @property CarbonImmutable $start_date
 * @property CarbonImmutable $end_date
 * @property bool $start_half
 * @property bool $end_half
 * @property string $days
 * @property TimeOffStatus $status
 * @property string|null $note
 * @property int|null $requested_by
 * @property int|null $decided_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 */
class TimeOffRequest extends Model
{
    use LogsActivity;

    protected $fillable = ['person_id', 'entity_id', 'type', 'start_date', 'end_date', 'start_half', 'end_half', 'days', 'status', 'note', 'requested_by', 'decided_by', 'decided_at', 'decision_note'];

    protected function casts(): array
    {
        return [
            'type' => TimeOffType::class,
            'status' => TimeOffStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'start_half' => 'boolean',
            'end_half' => 'boolean',
            'days' => 'decimal:1',
            'decided_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Notes may hold health details: never logged.
        return LogOptions::defaults()->useLogName('people')->logOnly(['type', 'start_date', 'end_date', 'days', 'status'])->logOnlyDirty()->dontLogEmptyChanges();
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

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * Requests touching [from, to].
     *
     * @param  Builder<TimeOffRequest>  $query
     */
    public function scopeOverlapping(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): void
    {
        $query->whereDate('start_date', '<=', $to->format('Y-m-d'))->whereDate('end_date', '>=', $from->format('Y-m-d'));
    }

    /**
     * Requested or approved (what holds the days).
     *
     * @param  Builder<TimeOffRequest>  $query
     */
    public function scopeStanding(Builder $query): void
    {
        $query->whereIn('status', [TimeOffStatus::Requested->value, TimeOffStatus::Approved->value]);
    }
}
