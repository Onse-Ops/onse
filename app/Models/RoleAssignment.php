<?php

namespace App\Models;

use App\Enums\RoleSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $role_id
 * @property int|null $entity_id
 * @property RoleSource $source
 */
class RoleAssignment extends Model
{
    protected $fillable = ['user_id', 'role_id', 'entity_id', 'source'];

    protected function casts(): array
    {
        return ['source' => RoleSource::class];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }
}
