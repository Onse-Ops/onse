<?php

namespace App\Models;

use App\Crypto\Address;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * "Transfers to/from this address are …" — applied to new inbox items.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $name
 * @property string $direction in | out | any
 * @property string|null $counterparty_address
 * @property string|null $currency_code
 * @property string $action expense | income | ignore
 * @property int|null $category_id
 * @property int|null $counterparty_id
 * @property string|null $description
 * @property bool $auto_post
 * @property int $priority
 * @property bool $is_active
 */
class WalletRule extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'name', 'direction', 'counterparty_address', 'currency_code', 'action', 'category_id', 'counterparty_id', 'description', 'auto_post', 'priority', 'is_active'];

    protected $attributes = ['direction' => 'any', 'auto_post' => false, 'priority' => 100, 'is_active' => true];

    protected function casts(): array
    {
        return ['auto_post' => 'boolean', 'is_active' => 'boolean', 'priority' => 'integer'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'category_id');
    }

    /** @return BelongsTo<Counterparty, $this> */
    public function counterparty(): BelongsTo
    {
        return $this->belongsTo(Counterparty::class);
    }

    public function matches(WalletTransaction $tx, Wallet $wallet): bool
    {
        return $this->is_active
            && $this->entity_id === $wallet->entity_id
            && ($this->direction === 'any' || $this->direction === $tx->direction)
            && ($this->currency_code === null || $this->currency_code === $tx->currency_code)
            && ($this->counterparty_address === null || Address::equals($this->counterparty_address, $tx->counterpartyAddress()));
    }
}
