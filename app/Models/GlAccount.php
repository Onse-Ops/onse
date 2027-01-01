<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Modules\Module;
use App\Modules\Modules;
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
    /** System accounts only the engine posts to (never offered as a category). */
    public const ENGINE_ONLY_KEYS = ['fx_gain_loss', 'crypto_revaluation', 'value_change', 'opening_balance', 'suspense', 'retained_earnings'];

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
     * Accounts a simple money-in / money-out entry may book against: the P&L
     * accounts of that side (revenue for income, expense for expenses) plus
     * balance-sheet accounts (owner contributions, shareholder loans,
     * dividends, prepayments…), which move money without being profit or cost.
     * Money accounts, intercompany accounts and engine-owned system accounts
     * are never offered.
     *
     * @param  Builder<GlAccount>  $query
     */
    public function scopeCategories(Builder $query, AccountType $type, bool $refunds = false): void
    {
        $query->whereIn('type', [$type, ...($refunds ? [AccountType::Expense] : []), AccountType::Asset, AccountType::Liability, AccountType::Equity])
            ->where('is_postable', true)
            ->where('is_active', true)
            ->whereNull('counterpart_entity_id')
            ->whereDoesntHave('moneyAccount')
            // Kept in one currency (client funds): booked by rules and manual journals.
            ->whereNull('currency_code')
            // `NOT IN` alone would also drop NULL keys (SQL three-valued logic).
            ->where(fn (Builder $q) => $q->whereNull('system_key')
                ->orWhereNotIn('system_key', self::ENGINE_ONLY_KEYS));
    }

    /**
     * Leaves out accounts that mean nothing to people who don't see the chart:
     * with accounting off, the ones only a module that is off would fill,
     * unless something was booked there or a commitment or rule is set
     * to. For lists to pick from, never for checking what was picked.
     *
     * @param  Builder<GlAccount>  $query
     */
    public function scopeOffered(Builder $query): void
    {
        if (Modules::on(Module::Accounting)) {
            return;
        }
        $keys = array_merge(...array_map(fn (Module $m) => Modules::on($m) ? [] : $m->systemAccounts(), Module::cases()));
        $query->where(fn (Builder $q) => $q->whereNull('system_key')->orWhereNotIn('system_key', $keys)->orWhereHas('lines')
            ->orWhereIn('id', Commitment::query()->whereNotNull('category_id')->select('category_id'))
            ->orWhereIn('id', WalletRule::query()->whereNotNull('category_id')->select('category_id'))
            ->orWhereIn('id', BankRule::query()->select('category_id')));
    }

    /**
     * Ordered for pickers: the P&L side first, then the balance sheet.
     *
     * @param  Builder<GlAccount>  $query
     */
    public function scopeOrderedForPicker(Builder $query): void
    {
        $query->orderByRaw("case when type in ('revenue', 'expense') then 0 else 1 end")->orderBy('code');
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
