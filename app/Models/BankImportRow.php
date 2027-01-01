<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One statement line (an inbox item).
 *
 * @property int $id
 * @property int $bank_import_id
 * @property int $money_account_id
 * @property CarbonImmutable $date
 * @property string $amount signed, account currency
 * @property string|null $description
 * @property string|null $reference
 * @property string|null $counterparty_name
 * @property string $status pending | booked | ignored | duplicate
 * @property int|null $journal_entry_id
 * @property bool $created_entry
 * @property bool $flagged_duplicate
 * @property int|null $bank_rule_id the rule that booked it by itself
 * @property int|null $resolved_by
 * @property CarbonImmutable|null $resolved_at
 */
class BankImportRow extends Model
{
    use LogsActivity;

    /** @var list<string> */
    protected static array $recordEvents = ['updated'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')
            ->logOnly(['status', 'journal_entry_id', 'flagged_duplicate'])
            ->logOnlyDirty()->dontLogEmptyChanges();
    }

    protected $fillable = ['bank_import_id', 'money_account_id', 'date', 'amount', 'description', 'reference', 'counterparty_name', 'status', 'flagged_duplicate'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:18', 'created_entry' => 'boolean', 'flagged_duplicate' => 'boolean', 'resolved_at' => 'datetime'];
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /** @return BelongsTo<BankRule, $this> */
    public function bankRule(): BelongsTo
    {
        return $this->belongsTo(BankRule::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
