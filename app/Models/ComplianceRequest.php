<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A company asked a person for missing compliance documents (mailed to
 * their login). Kept as the record of when and what was asked.
 *
 * @property int $id
 * @property int $entity_id
 * @property int $person_id
 * @property list<string> $requirements ComplianceRequirement values
 * @property int|null $requested_by_id
 * @property CarbonImmutable $created_at
 */
class ComplianceRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'requirements' => 'array',
            'created_at' => 'immutable_datetime',
        ];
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

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id');
    }
}
