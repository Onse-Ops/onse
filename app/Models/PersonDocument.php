<?php

namespace App\Models;

use App\Enums\PersonDocumentType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A scan of an identity or tax document. The file is encrypted at rest
 * (PersonDocuments), the number is an encrypted column.
 *
 * @property int $id
 * @property int $person_id
 * @property int|null $entity_id the company it concerns (e.g. source of funds for an investment in it)
 * @property PersonDocumentType $type
 * @property string|null $number
 * @property string|null $country
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $expires_on
 * @property string|null $description
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property int|null $uploaded_by_id
 * @property CarbonImmutable|null $verified_at
 * @property int|null $verified_by_id
 * @property CarbonImmutable|null $expiry_reminded_at
 * @property CarbonImmutable $created_at
 */
class PersonDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => PersonDocumentType::class,
            'number' => 'encrypted',
            'issued_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'verified_at' => 'immutable_datetime',
            'expiry_reminded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'size' => 'integer',
        ];
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * Not kept for one company: what HR flows (onboarding, profile progress,
     * agreement merge fields) may rely on.
     *
     * @param  Builder<self>  $query
     */
    public function scopeGeneral(Builder $query): void
    {
        $query->whereNull('entity_id');
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /**
     * Seen only by the person and compliance (not HR through people.manage):
     * money documents, and anything filed for one company.
     */
    public function isComplianceOnly(): bool
    {
        return $this->type->isFinancial() || $this->entity_id !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_id');
    }

    public function isExpired(?CarbonImmutable $on = null): bool
    {
        return $this->expires_on !== null && $this->expires_on->lt(($on ?? CarbonImmutable::today())->startOfDay());
    }
}
