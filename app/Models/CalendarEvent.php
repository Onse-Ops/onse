<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A company event on the people calendar (offsite, party, deadline…), for
 * one company or (entity_id null) the whole group.
 *
 * @property int $id
 * @property int|null $entity_id
 * @property string $title
 * @property string|null $description
 * @property string $kind event | deadline
 * @property CarbonImmutable $start_date
 * @property CarbonImmutable|null $end_date
 * @property string|null $time HH:MM
 * @property bool $recurring every year
 * @property int|null $created_by
 */
class CalendarEvent extends Model
{
    use LogsActivity;

    public const KINDS = ['event', 'deadline'];

    protected $fillable = ['entity_id', 'title', 'description', 'kind', 'start_date', 'end_date', 'time', 'recurring', 'created_by'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'recurring' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('people')->logOnly(['entity_id', 'title', 'kind', 'start_date', 'end_date', 'time', 'recurring'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    public function lastDate(): CarbonImmutable
    {
        return $this->end_date ?? $this->start_date;
    }
}
