<?php

namespace App\Models;

use App\Models\Concerns\HasEffectivePeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A shareholding: `owner` (entity or person) holds `percentage` of `entity`.
 *
 * @property int $id
 * @property int $entity_id
 * @property int|null $owner_entity_id
 * @property int|null $owner_person_id
 * @property string $percentage decimal string, e.g. "51.0000"
 * @property string|null $share_class
 * @property int|null $shares
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 * @property string|null $notes
 */
class EntityOwnership extends Model
{
    use HasEffectivePeriod, LogsActivity;

    protected $fillable = [
        'entity_id', 'owner_entity_id', 'owner_person_id', 'percentage', 'share_class',
        'shares', 'effective_from', 'effective_to', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'percentage' => 'decimal:4',
            'shares' => 'integer',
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

    /** @return BelongsTo<Entity, $this> */
    public function ownerEntity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'owner_entity_id');
    }

    /** @return BelongsTo<Person, $this> */
    public function ownerPerson(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'owner_person_id');
    }

    public function ownerName(): string
    {
        return $this->ownerEntity !== null ? $this->ownerEntity->name : (string) $this->ownerPerson?->displayName();
    }

    /** Percentage in ten-thousandths of a percent (100% = 1 000 000), for exact sums. */
    public function units(): int
    {
        return self::toUnits((string) $this->percentage);
    }

    public static function toUnits(string $percentage): int
    {
        [$whole, $fraction] = array_pad(explode('.', $percentage, 2), 2, '');

        return ((int) $whole) * 10000 + (int) str_pad(substr($fraction, 0, 4), 4, '0');
    }
}
