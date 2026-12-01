<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A tag over entities ("EU ops", "Crypto") for filtering and, later,
 * partial consolidations.
 *
 * @property int $id
 * @property string $name
 * @property string $color
 * @property string|null $description
 */
class EntityGroup extends Model
{
    use LogsActivity;

    public const COLORS = ['slate', 'red', 'amber', 'green', 'teal', 'blue', 'violet', 'pink'];

    protected $fillable = ['name', 'color', 'description'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('holding')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsToMany<Entity, $this> */
    public function entities(): BelongsToMany
    {
        return $this->belongsToMany(Entity::class, 'entity_group_entity');
    }
}
