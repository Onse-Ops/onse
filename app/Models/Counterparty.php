<?php

namespace App\Models;

use App\Enums\CounterpartyKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A vendor or customer, shared across the holding.
 *
 * @property int $id
 * @property string $name
 * @property CounterpartyKind $kind
 * @property string|null $tax_id
 * @property string|null $country
 * @property string|null $address billing address, printed on invoices
 * @property string|null $email
 * @property string|null $website
 * @property string|null $login email or username used on their site (never a password)
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 * @property-read int|null $lines_count
 */
class Counterparty extends Model
{
    use LogsActivity;

    protected $fillable = ['name', 'kind', 'tax_id', 'country', 'address', 'email', 'website', 'login', 'notes'];

    protected function casts(): array
    {
        return ['kind' => CounterpartyKind::class, 'archived_at' => 'datetime'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }

    /** @param Builder<Counterparty> $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /** @return HasMany<CounterpartyDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(CounterpartyDocument::class);
    }

    /** @return HasMany<Agreement, $this> */
    public function agreements(): HasMany
    {
        return $this->hasMany(Agreement::class);
    }
}
