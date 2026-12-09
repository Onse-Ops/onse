<?php

namespace App\Models;

use App\Enums\EntityFieldType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A field an owner adds to every company (Settings → Company fields): its
 * values live in `entities.custom_fields`, keyed by this id.
 *
 * @property int $id
 * @property string $label
 * @property EntityFieldType $type
 * @property list<string>|null $options
 * @property int $position
 */
class EntityField extends Model
{
    use LogsActivity;

    protected $fillable = ['label', 'type', 'options', 'position'];

    protected function casts(): array
    {
        return [
            'type' => EntityFieldType::class,
            'options' => 'array',
            'position' => 'integer',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('position')->orderBy('id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('holding')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }
}
