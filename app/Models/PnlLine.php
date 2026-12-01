<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One row of the holding-wide P&L structure.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $kind line | subtotal
 * @property string $type revenue | expense
 * @property int $position
 */
class PnlLine extends Model
{
    use LogsActivity;

    protected $fillable = ['code', 'name', 'kind', 'type', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('budgets')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function isSubtotal(): bool
    {
        return $this->kind === 'subtotal';
    }

    /** Shown name: default names are translated, custom ones as typed. */
    public function label(): string
    {
        return __($this->name);
    }

    /** @param Builder<PnlLine> $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<GlAccount, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(GlAccount::class);
    }
}
