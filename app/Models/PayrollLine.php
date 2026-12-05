<?php

namespace App\Models;

use App\Ledger\Money;
use App\People\PayoutSeal;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One person's pay in a run. Amounts are in `currency_code`:
 *   gross = base + bonus + allowance   (the expense)
 *   net   = gross − deduction          (owed to the person)
 *   employer_tax                       (extra employer cost, owed to the state)
 *
 * @property int $id
 * @property int $payroll_run_id
 * @property int $person_id
 * @property int|null $engagement_id
 * @property int|null $compensation_id
 * @property string $kind salary | contractor
 * @property string $currency_code
 * @property string $computed_base
 * @property string $base
 * @property bool $base_overridden
 * @property bool $skipped nothing to enter this month (hand-entered pay confirmed empty)
 * @property string $bonus
 * @property string $allowance
 * @property string $deduction
 * @property string $employer_tax
 * @property string $payout_method bank | crypto
 * @property string|null $note
 * @property string|null $calculation
 * @property string|null $invoice_path
 * @property string|null $invoice_name
 * @property string|null $accrual_rate
 * @property int|null $pay_from_account_id planned paying account (payout plan)
 * @property array{details: array<string, string|null>|null, seal: string|null}|null $payout_snapshot the person's approved payout details when the run was approved
 */
class PayrollLine extends Model
{
    use LogsActivity;

    public const COMPONENTS = ['base', 'bonus', 'allowance', 'deduction', 'employer_tax'];

    protected $fillable = [
        'person_id', 'engagement_id', 'compensation_id', 'kind', 'currency_code', 'computed_base', 'base', 'base_overridden',
        'bonus', 'allowance', 'deduction', 'employer_tax', 'payout_method', 'note', 'calculation',
    ];

    protected $attributes = ['skipped' => false];

    protected function casts(): array
    {
        return [
            'computed_base' => 'decimal:18',
            'base' => 'decimal:18',
            'base_overridden' => 'boolean',
            'skipped' => 'boolean',
            'bonus' => 'decimal:18',
            'allowance' => 'decimal:18',
            'deduction' => 'decimal:18',
            'employer_tax' => 'decimal:18',
            'accrual_rate' => 'decimal:18',
            'payout_snapshot' => 'encrypted:array',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('payroll')
            ->logOnly(['base', 'bonus', 'allowance', 'deduction', 'employer_tax', 'skipped', 'note', 'invoice_name', 'invoice_path'])
            ->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** Keep the person's approved payout details as they are now (on approval). */
    public function snapshotPayout(): void
    {
        $person = $this->person;
        $this->payout_snapshot = ['details' => $person->payout_details, 'seal' => $person->payout_seal];
    }

    /**
     * Where this line is paid: the details approved with the run, or (runs
     * approved before snapshots) the person's current approved ones.
     *
     * @return array<string, string|null>|null
     */
    public function payoutDetails(): ?array
    {
        return $this->payout_snapshot !== null ? $this->payout_snapshot['details'] : $this->person->payout_details;
    }

    /** Those details are as the app saved them for this person (PayoutSeal). */
    public function payoutIntact(): bool
    {
        return $this->payout_snapshot !== null
            ? PayoutSeal::valid($this->person_id, $this->payout_snapshot['details'], $this->payout_snapshot['seal'])
            : $this->person->payoutIntact();
    }

    public function gross(): BigDecimal
    {
        return Money::of($this->base)->plus($this->bonus)->plus($this->allowance);
    }

    public function net(): BigDecimal
    {
        return $this->gross()->minus($this->deduction);
    }

    /** Settled so far (line currency), excluding reversed payments. */
    public function settled(): BigDecimal
    {
        $sum = $this->paymentItems()->whereHas('payment', fn ($q) => $q->whereNull('reversed_at'))->pluck('settled');

        return $sum->reduce(fn (BigDecimal $c, $v) => $c->plus((string) $v), BigDecimal::zero());
    }

    /** @return BelongsTo<PayrollRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** @return BelongsTo<Engagement, $this> */
    public function engagement(): BelongsTo
    {
        return $this->belongsTo(Engagement::class);
    }

    /** @return HasMany<PayrollPaymentItem, $this> */
    public function paymentItems(): HasMany
    {
        return $this->hasMany(PayrollPaymentItem::class);
    }
}
