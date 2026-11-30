<?php

namespace App\Models;

use App\Enums\AgreementType;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property int $id
 * @property string $name
 * @property AgreementType $type
 * @property string $body
 * @property bool $is_active
 */
class AgreementTemplate extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'type', 'body', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['type' => AgreementType::class, 'is_active' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('people')->logOnly(['name', 'type', 'is_active'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
