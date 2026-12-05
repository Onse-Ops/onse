<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A company-owned on-chain address, tracked read-only.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $chain
 * @property string $address
 * @property string $label
 * @property string $custodian
 * @property CarbonImmutable $sync_from
 * @property bool $is_active
 * @property bool $pays_payroll chosen to pay people
 * @property bool $payroll_default suggested first for payroll on its network
 * @property CarbonImmutable|null $last_synced_at
 * @property string|null $last_sync_error
 * @property CarbonImmutable|null $sync_requested_at
 * @property int|null $created_by
 * @property-read int|null $pending_count  withCount alias
 */
class Wallet extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'chain', 'address', 'label', 'custodian', 'sync_from', 'is_active', 'pays_payroll', 'payroll_default', 'created_by'];

    protected $attributes = ['is_active' => true, 'pays_payroll' => false, 'payroll_default' => false, 'custodian' => 'self'];

    protected function casts(): array
    {
        return ['sync_from' => 'date', 'is_active' => 'boolean', 'pays_payroll' => 'boolean', 'payroll_default' => 'boolean', 'last_synced_at' => 'datetime', 'sync_requested_at' => 'datetime'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logOnly(['entity_id', 'chain', 'address', 'label', 'custodian', 'sync_from', 'is_active', 'pays_payroll', 'payroll_default'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return HasMany<WalletToken, $this> */
    public function tokens(): HasMany
    {
        return $this->hasMany(WalletToken::class);
    }

    /** @return HasMany<WalletTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /** @return array<string, mixed> */
    public function chainConfig(): array
    {
        return (array) config('crypto.chains.'.$this->chain, []);
    }

    public function explorerUrl(): ?string
    {
        $pattern = $this->chainConfig()['explorer_address'] ?? null;

        return is_string($pattern) ? str_replace('{address}', $this->address, $pattern) : null;
    }

    public function explorerTxUrl(string $hash): ?string
    {
        $pattern = $this->chainConfig()['explorer_tx'] ?? null;

        return is_string($pattern) ? str_replace('{hash}', $hash, $pattern) : null;
    }
}
