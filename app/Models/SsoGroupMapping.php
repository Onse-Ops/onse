<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Maps an Authentik group to a role, globally or within one entity.
 *
 * @property int $id
 * @property string $group
 * @property int $role_id
 * @property int|null $entity_id
 */
class SsoGroupMapping extends Model
{
    use LogsActivity;

    protected $fillable = ['group', 'role_id', 'entity_id'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('rbac')->logFillable();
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
