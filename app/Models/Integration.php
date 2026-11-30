<?php

namespace App\Models;

use App\Integrations\IntegrationAbility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An external service pushing data over the REST API (/api/v1). It acts as
 * its own service user (`user`), never as the person who set it up.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property list<string> $abilities
 * @property list<int>|null $entity_ids NULL = all entities
 * @property int|null $created_by
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 */
class Integration extends Model
{
    protected $fillable = ['user_id', 'name', 'abilities', 'entity_ids', 'created_by', 'revoked_at'];

    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'entity_ids' => 'array',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<ApiReceipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(ApiReceipt::class);
    }

    /** @return list<IntegrationAbility> */
    public function abilityList(): array
    {
        return array_values(array_filter(array_map(fn ($a) => IntegrationAbility::tryFrom((string) $a), $this->abilities ?? [])));
    }

    public function allows(IntegrationAbility $ability): bool
    {
        return $this->revoked_at === null && in_array($ability, $this->abilityList(), true);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** @return list<int>|null */
    public function entityIds(): ?array
    {
        return $this->entity_ids === null ? null : array_map('intval', $this->entity_ids);
    }
}
