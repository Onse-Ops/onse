<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Rent, subscriptions…: drafts an expense or income on schedule.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $type expense | income
 * @property int $money_account_id
 * @property int $category_id
 * @property int|null $counterparty_id
 * @property string $amount
 * @property string $description
 * @property int $every_months
 * @property CarbonImmutable $next_date
 * @property CarbonImmutable|null $end_date
 * @property bool $is_active
 * @property int|null $last_entry_id
 * @property int|null $created_by
 * @property CarbonImmutable|null $anchor_date first occurrence; later ones are anchor + n × interval
 * @property int $occurrences
 * @property int|null $updated_by
 */
class RecurringTemplate extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'type', 'money_account_id', 'category_id', 'counterparty_id', 'amount', 'description', 'every_months', 'next_date', 'end_date', 'is_active'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:18', 'next_date' => 'date', 'end_date' => 'date', 'anchor_date' => 'date', 'occurrences' => 'integer', 'is_active' => 'boolean', 'every_months' => 'integer'];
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

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'category_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
