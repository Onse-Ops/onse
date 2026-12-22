<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A company card that commitments are charged to: the last four digits and
 * the expiry only, never the full number.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $label
 * @property string $last4
 * @property CarbonImmutable $expires_on last day it works (end of the expiry month)
 * @property int|null $money_account_id the account it draws on
 * @property int|null $person_id who holds it
 * @property CarbonImmutable|null $archived_at
 * @property CarbonImmutable|null $expiry_reminded_at
 */
class PaymentCard extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'label', 'last4', 'expires_on', 'money_account_id', 'person_id'];

    protected function casts(): array
    {
        return ['expires_on' => 'immutable_date', 'archived_at' => 'immutable_datetime', 'expiry_reminded_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        // Replaced by a new one: warn again before that one expires.
        static::updating(function (self $card) {
            if ($card->isDirty('expires_on')) {
                $card->expiry_reminded_at = null;
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logOnly([...$this->fillable, 'archived_at'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function name(): string
    {
        return "{$this->label} ·· {$this->last4}";
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('archived_at');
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

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return HasMany<Commitment, $this> */
    public function commitments(): HasMany
    {
        return $this->hasMany(Commitment::class);
    }
}
