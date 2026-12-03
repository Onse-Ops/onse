<?php

namespace App\Models;

use App\Enums\TaxKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A tax rate a company uses on its invoices (VAT, GST, sales tax…).
 *
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property string $rate percent, e.g. "21.0000"
 * @property TaxKind $kind
 * @property string|null $note printed on the invoice (e.g. the reverse-charge wording)
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 */
class TaxRate extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'name', 'rate', 'kind', 'note', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['kind' => TaxKind::class, 'rate' => 'decimal:4', 'is_active' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }
}
