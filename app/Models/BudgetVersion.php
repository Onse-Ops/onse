<?php

namespace App\Models;

use App\Enums\BudgetStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A budget for one fiscal year (e.g. "2027 Budget v1"), all entities.
 *
 * @property int $id
 * @property int $year
 * @property string $name
 * @property BudgetStatus $status
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 */
class BudgetVersion extends Model
{
    use LogsActivity;

    protected $fillable = ['year', 'name'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['year' => 'integer', 'status' => BudgetStatus::class, 'approved_at' => 'datetime'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('budgets')->logOnly(['name', 'status'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** The budget compared with actuals of $year: the latest approved/locked one, else the latest draft. */
    public static function forYear(int $year): ?self
    {
        return self::query()->where('year', $year)
            ->orderByRaw("case when status in ('approved', 'locked') then 0 else 1 end")
            ->orderByDesc('id')->first();
    }

    /** @return HasMany<BudgetAmount, $this> */
    public function amounts(): HasMany
    {
        return $this->hasMany(BudgetAmount::class);
    }
}
