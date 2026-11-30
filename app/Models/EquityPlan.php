<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property string|null $share_class
 * @property int $pool_size
 * @property string|null $notes
 */
class EquityPlan extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'name', 'share_class', 'pool_size', 'notes'];

    protected function casts(): array
    {
        return ['pool_size' => 'integer'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('equity')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return HasMany<EquityGrant, $this> */
    public function grants(): HasMany
    {
        return $this->hasMany(EquityGrant::class);
    }
}
