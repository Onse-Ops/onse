<?php

namespace App\Models;

use App\Enums\AccountType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A general-ledger account of one entity.
 *
 * @property int $id
 * @property int $entity_id
 * @property int|null $parent_id
 * @property string $code
 * @property string $name
 * @property AccountType $type
 * @property string|null $currency_code
 * @property string|null $system_key
 * @property int|null $counterpart_entity_id
 * @property bool $is_intercompany
 * @property bool $is_postable
 * @property bool $is_active
 * @property string|null $description
 * @property int|null $pnl_line_id
 * @property-read int|null $lines_count
 */
class GlAccount extends Model
{
    use LogsActivity;

    protected $fillable = [
        'entity_id', 'parent_id', 'code', 'name', 'type', 'currency_code', 'system_key',
        'counterpart_entity_id', 'is_intercompany', 'is_postable', 'is_active', 'description', 'pnl_line_id',
    ];

    protected $attributes = [
        'is_intercompany' => false,
        'is_postable' => true,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'is_intercompany' => 'boolean',
            'is_postable' => 'boolean',
            'is_active' => 'boolean',
        ];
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

    /** @return BelongsTo<GlAccount, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<GlAccount, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /** @return HasOne<MoneyAccount, $this> */
    public function moneyAccount(): HasOne
    {
        return $this->hasOne(MoneyAccount::class);
    }

    /** @return BelongsTo<Entity, $this> */
    public function counterpartEntity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'counterpart_entity_id');
    }

    /**
     * Expense or revenue accounts usable as categories on the simple forms.
     *
     * @param  Builder<GlAccount>  $query
     */
    public function scopeCategories(Builder $query, AccountType $type): void
    {
        $query->where('type', $type)
            ->where('is_postable', true)
            ->where('is_active', true)
            ->whereNull('counterpart_entity_id')
            ->whereDoesntHave('moneyAccount')
            // `NOT IN` alone would also drop NULL keys (SQL three-valued logic).
            ->where(fn (Builder $q) => $q->whereNull('system_key')
                ->orWhereNotIn('system_key', ['fx_gain_loss', 'crypto_revaluation', 'opening_balance', 'suspense']));
    }

    public function label(): string
    {
        return $this->code.' · '.$this->name;
    }

    public function hasPostings(): bool
    {
        return $this->lines()->exists();
    }
}
