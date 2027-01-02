<?php

namespace App\Models;

use App\Enums\EntityStatus;
use App\Enums\Permission;
use App\Ledger\ChartOfAccounts;
use Carbon\CarbonImmutable;
use Database\Factories\EntityFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A legal entity of the holding.
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $legal_name
 * @property string|null $legal_form
 * @property string|null $country
 * @property string $functional_currency
 * @property EntityStatus $status
 * @property string|null $registration_number
 * @property string|null $tax_id
 * @property string|null $vat_id
 * @property string|null $address
 * @property CarbonImmutable|null $incorporation_date
 * @property int $fiscal_year_start_month
 * @property string|null $expense_approval_threshold
 * @property string|null $website
 * @property string|null $email
 * @property string|null $logo_path
 * @property string|null $notes legacy single note; the log is entity_notes
 * @property array<int|string, mixed>|null $custom_fields values of EntityField, keyed by its id
 * @property string|null $governing_law
 * @property string|null $dispute_courts
 * @property string|null $invoice_prefix
 * @property int $invoice_due_days
 * @property string|null $invoice_footer
 * @property string|null $annual_leave_days vacation days a year; null = not tracked
 * @property string $leave_carry_over_days unused days that move to next year (at most)
 * @property int|null $notice_period_days
 * @property list<int>|null $work_week ISO weekdays worked; null = Monday to Friday
 * @property-read int|null $officers_count  withCount alias
 * @property-read int|null $subsidiaries_count  withCount alias
 */
class Entity extends Model
{
    /**
     * Locks a company's books: one poster (or month close) at a time. Not
     * `for update`: a new entry holds a light lock on its company through the
     * foreign key, so two people recording at once would wait for each other.
     */
    public const string BOOKS_LOCK = 'for no key update';

    /** @use HasFactory<EntityFactory> */
    use HasFactory, LogsActivity;

    protected $fillable = [
        'code', 'name', 'legal_name', 'legal_form', 'country', 'functional_currency', 'status',
        'registration_number', 'tax_id', 'vat_id', 'address', 'incorporation_date',
        'fiscal_year_start_month', 'website', 'email', 'notes', 'expense_approval_threshold',
        'governing_law', 'dispute_courts', 'invoice_prefix', 'invoice_due_days', 'invoice_footer',
        'custom_fields',
    ];

    protected $attributes = [
        'status' => 'active',
        'functional_currency' => 'EUR',
        'fiscal_year_start_month' => 1,
    ];

    protected function casts(): array
    {
        return [
            'status' => EntityStatus::class,
            'incorporation_date' => 'date',
            'fiscal_year_start_month' => 'integer',
            'annual_leave_days' => 'decimal:1',
            'leave_carry_over_days' => 'decimal:1',
            'notice_period_days' => 'integer',
            'work_week' => 'array',
            'custom_fields' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Every entity gets the default chart of accounts.
        static::created(fn (Entity $entity) => ChartOfAccounts::ensureFor($entity));
    }

    /** @return HasMany<EntityDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(EntityDocument::class);
    }

    /** @return HasMany<EntityNote, $this> */
    public function noteLog(): HasMany
    {
        return $this->hasMany(EntityNote::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('holding')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /**
     * Shareholdings in this entity (who owns it).
     *
     * @return HasMany<EntityOwnership, $this>
     */
    public function shareholders(): HasMany
    {
        return $this->hasMany(EntityOwnership::class);
    }

    /**
     * Shareholdings this entity holds in others (its subsidiaries).
     *
     * @return HasMany<EntityOwnership, $this>
     */
    public function holdings(): HasMany
    {
        return $this->hasMany(EntityOwnership::class, 'owner_entity_id');
    }

    /** @return HasMany<GlAccount, $this> */
    public function glAccounts(): HasMany
    {
        return $this->hasMany(GlAccount::class);
    }

    /** @return HasMany<EntityOfficer, $this> */
    public function officers(): HasMany
    {
        return $this->hasMany(EntityOfficer::class);
    }

    /** @return BelongsToMany<EntityGroup, $this> */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(EntityGroup::class, 'entity_group_entity');
    }

    /**
     * Entities to offer when starting something new: active ones, plus any
     * already chosen (an existing record's entity stays pickable when the
     * entity has since gone dormant or been liquidated).
     *
     * @param  Builder<Entity>  $query
     * @param  int|iterable<int>|null  $keep
     */
    public function scopeSelectable(Builder $query, int|iterable|null $keep = null): void
    {
        $keep = $keep === null ? [] : (is_int($keep) ? [$keep] : collect($keep)->filter()->values()->all());

        $query->where(fn (Builder $q) => $q->where($this->qualifyColumn('status'), EntityStatus::Active)
            ->when($keep !== [], fn (Builder $q) => $q->orWhereIn($this->qualifyColumn('id'), $keep)));
    }

    /**
     * Restrict to entities the user holds the given permission in.
     *
     * @param  Builder<Entity>  $query
     */
    public function scopeAccessibleBy(Builder $query, User $user, Permission $permission): void
    {
        $ids = $user->access()->entityIdsWith($permission);

        if ($ids !== null) {
            $query->whereIn($this->qualifyColumn('id'), $ids);
        }
    }
}
