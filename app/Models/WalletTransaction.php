<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One on-chain movement of a tracked asset (an inbox item).
 *
 * @property int $id
 * @property int $wallet_id
 * @property int $wallet_token_id
 * @property string $tx_hash
 * @property int $log_index
 * @property int|null $block_number
 * @property CarbonImmutable $occurred_at
 * @property string $direction in | out | self
 * @property string $from_address
 * @property string $to_address
 * @property string $amount
 * @property string $currency_code
 * @property string|null $fee_amount
 * @property string|null $fee_currency
 * @property string $status pending | categorised | ignored
 * @property bool $manual_only sent back to the inbox by a person: rules skip it
 * @property int|null $journal_entry_id
 * @property int|null $wallet_rule_id
 * @property int|null $resolved_by
 * @property CarbonImmutable|null $resolved_at
 * @property array<string, mixed>|null $raw
 */
class WalletTransaction extends Model
{
    use LogsActivity;

    /** @var list<string> */
    protected static array $recordEvents = ['updated'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')
            // Imports are not logged (the sync is); resolving one is.
            ->logOnly(['status', 'journal_entry_id', 'wallet_rule_id'])
            ->logOnlyDirty()->dontLogEmptyChanges();
    }

    public const PENDING = 'pending';

    /**
     * Outgoing stablecoin transfers below this look like a fee paid in the
     * token (wallet apps that pay TRON energy in USDT): offered as a one-click
     * network fee.
     */
    public const SMALL_FEE_LIMIT = '10';

    public const CATEGORISED = 'categorised';

    public const IGNORED = 'ignored';

    protected $fillable = [
        'wallet_id', 'wallet_token_id', 'tx_hash', 'log_index', 'block_number', 'occurred_at', 'direction',
        'from_address', 'to_address', 'amount', 'currency_code', 'fee_amount', 'fee_currency', 'raw',
    ];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'amount' => 'decimal:18',
            'fee_amount' => 'decimal:18',
            'raw' => 'array',
            'resolved_at' => 'datetime',
            'manual_only' => 'boolean',
            'log_index' => 'integer',
            'block_number' => 'integer',
        ];
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    /** @return BelongsTo<WalletToken, $this> */
    public function walletToken(): BelongsTo
    {
        return $this->belongsTo(WalletToken::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsTo<WalletRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(WalletRule::class, 'wallet_rule_id');
    }

    /** The other side's address. */
    public function counterpartyAddress(): string
    {
        return $this->direction === 'in' ? $this->from_address : $this->to_address;
    }

    public function looksLikeFee(): bool
    {
        $amount = BigDecimal::of($this->amount);

        return $this->direction === 'out' && $amount->isPositive()
            && $amount->isLessThan(self::SMALL_FEE_LIMIT)
            && Currency::kindOf($this->currency_code) === 'stablecoin';
    }

    /** @param Builder<WalletTransaction> $query */
    public function scopePending(Builder $query): void
    {
        $query->where('status', self::PENDING);
    }
}
