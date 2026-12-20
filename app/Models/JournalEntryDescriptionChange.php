<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A former description of a posted entry. Append-only (app + Postgres);
 * written only by Ledger::changeDescription.
 *
 * @property int $id
 * @property int $journal_entry_id
 * @property string $old_description
 * @property string $new_description
 * @property int|null $changed_by
 * @property CarbonImmutable $created_at
 */
class JournalEntryDescriptionChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['journal_entry_id', 'old_description', 'new_description', 'changed_by'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Description history is append-only.'));
        static::deleting(fn () => throw new LogicException('Description history is append-only.'));
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
