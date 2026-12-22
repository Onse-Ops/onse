<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Something we pay, or are paid, on repeat: a subscription, rent, a client's
 * retainer. Write through App\Commitments\Commitments.
 *
 * @property int $id
 * @property int $entity_id
 * @property string $type expense | income
 * @property int $money_account_id paid from / received into
 * @property int $category_id
 * @property int|null $counterparty_id
 * @property string $amount the usual amount, in currency_code
 * @property string|null $amount_min
 * @property string|null $amount_max
 * @property string|null $currency_code what they charge in (null reads as the account's)
 * @property string $description its name, also used for the entries it books
 * @property int $every_months
 * @property CarbonImmutable $next_date
 * @property CarbonImmutable|null $end_date
 * @property bool $is_active
 * @property PaymentMethod|null $payment_method null = converted from a template, not set yet
 * @property int|null $payment_card_id
 * @property int $grace_days days after the due date before they block the service
 * @property int|null $counterparty_document_id the contract behind it
 * @property CarbonImmutable|null $renews_on
 * @property int|null $notice_days how long before renews_on it must be cancelled
 * @property bool $auto_renew
 * @property CarbonImmutable|null $renewal_reminded_at
 * @property bool $creates_drafts drafts a transaction on each date
 * @property string|null $notes
 * @property int|null $last_entry_id
 * @property int|null $created_by whose name its drafts are recorded in
 * @property CarbonImmutable|null $anchor_date first occurrence; later ones are anchor + n × interval
 * @property int $occurrences
 * @property int|null $updated_by
 */
class Commitment extends Model
{
    use LogsActivity;

    protected $table = 'commitments';

    /** The column's default, known before the row is read back. */
    protected $attributes = ['is_active' => true];

    protected $fillable = [
        'entity_id', 'type', 'money_account_id', 'category_id', 'counterparty_id', 'amount', 'amount_min', 'amount_max', 'currency_code',
        'description', 'every_months', 'next_date', 'end_date', 'is_active', 'payment_method', 'payment_card_id', 'grace_days',
        'counterparty_document_id', 'renews_on', 'notice_days', 'auto_renew', 'creates_drafts', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:18', 'amount_min' => 'decimal:18', 'amount_max' => 'decimal:18',
            'next_date' => 'date', 'end_date' => 'date', 'anchor_date' => 'date', 'renews_on' => 'date', 'renewal_reminded_at' => 'datetime',
            'occurrences' => 'integer', 'every_months' => 'integer', 'grace_days' => 'integer', 'notice_days' => 'integer',
            'is_active' => 'boolean', 'auto_renew' => 'boolean', 'creates_drafts' => 'boolean',
            'payment_method' => PaymentMethod::class,
        ];
    }

    protected static function booted(): void
    {
        // The next renewal is reminded again.
        static::updating(function (self $c) {
            if ($c->isDirty(['renews_on', 'notice_days'])) {
                $c->renewal_reminded_at = null;
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('finance')->logFillable()->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function currency(): string
    {
        return $this->currency_code ?? $this->moneyAccount->currency_code;
    }

    /** Whether drafts can still be recorded in its author's name. */
    public function authorCanPost(): bool
    {
        return $this->creator !== null && $this->creator->is_active && $this->creator->can(Permission::FinancePost->value, $this->entity_id);
    }

    /** The last day to cancel before it renews; null without a renewal date. */
    public function cancelBy(): ?CarbonImmutable
    {
        return $this->renews_on?->subDays($this->notice_days ?? 0);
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

    /** @return BelongsTo<PaymentCard, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(PaymentCard::class, 'payment_card_id');
    }

    /** @return BelongsTo<CounterpartyDocument, $this> */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(CounterpartyDocument::class, 'counterparty_document_id');
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function lastEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'last_entry_id');
    }

    /**
     * Who looks after it: reminded about it and able to confirm payments.
     *
     * @return BelongsToMany<User, $this>
     */
    public function responsibles(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'commitment_user', 'commitment_id', 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
