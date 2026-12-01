<?php

namespace App\Models;

use App\Enums\OfficerRole;
use App\Models\Concerns\HasEffectivePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $entity_id
 * @property int $person_id
 * @property OfficerRole $role
 * @property string|null $title
 * @property bool $can_sign
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 * @property string|null $notes
 */
class EntityOfficer extends Model
{
    use HasEffectivePeriod, LogsActivity;

    protected $fillable = ['entity_id', 'person_id', 'role', 'title', 'can_sign', 'effective_from', 'effective_to', 'notes'];

    protected function casts(): array
    {
        return [
            'role' => OfficerRole::class,
            'can_sign' => 'boolean',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('holding')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
