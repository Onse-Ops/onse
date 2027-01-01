<?php

namespace App\Models;

use App\Enums\JournalStatus;
use App\Enums\JournalType;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A journal entry. Posted entries are immutable (app + Postgres triggers)
 * apart from their description (Ledger::changeDescription, with history);
 * corrections are reversals. Changes are audited by App\Ledger\Ledger.
 *
 * @property int $id
 * @property int $entity_id
 * @property string|null $number
 * @property CarbonImmutable $date
 * @property string $description
 * @property JournalStatus $status
 * @property JournalType $type
 * @property string|null $group_uuid
 * @property int|null $reversal_of_id
 * @property array<string, mixed>|null $meta
 * @property int|null $created_by
 * @property int|null $posted_by
 * @property int|null $last_edited_by
 * @property CarbonImmutable|null $posted_at
 */
class JournalEntry extends Model
{
    protected $fillable = ['entity_id', 'date', 'description', 'status', 'type', 'group_uuid', 'reversal_of_id', 'meta', 'created_by'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'status' => JournalStatus::class,
            'type' => JournalType::class,
            'meta' => 'array',
            'posted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return HasMany<JournalEntryDescriptionChange, $this> */
    public function descriptionChanges(): HasMany
    {
        return $this->hasMany(JournalEntryDescriptionChange::class);
    }

    /** @return HasMany<WalletTransaction, $this> */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /** @return HasMany<JournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    /** @return HasOne<JournalEntry, $this> */
    public function reversedBy(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function isPosted(): bool
    {
        return $this->status === JournalStatus::Posted;
    }

    /** The other entry of an intercompany pair. */
    public function sibling(): ?self
    {
        return $this->group_uuid === null ? null
            : self::query()->where('group_uuid', $this->group_uuid)->whereKeyNot($this->id)->first();
    }

    /** What was debited in one currency, in that currency: the parts of a split payment together. */
    public function debitedIn(string $currency): BigDecimal
    {
        return $this->lines
            ->filter(fn (JournalLine $l) => $l->currency_code === $currency && BigDecimal::of($l->debit)->isPositive())
            ->reduce(fn (BigDecimal $sum, JournalLine $l) => $sum->plus($l->amount), BigDecimal::zero());
    }
}
