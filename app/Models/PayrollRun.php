<?php

namespace App\Models;

use App\Enums\PayrollStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A monthly payroll of one entity.
 *
 * @property int $id
 * @property int $entity_id
 * @property CarbonImmutable $period first day of the month
 * @property PayrollStatus $status
 * @property int|null $accrual_entry_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property CarbonImmutable|null $submitted_at
 * @property int|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $paid_at
 */
class PayrollRun extends Model
{
    use LogsActivity;

    protected $fillable = ['entity_id', 'period', 'notes'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'period' => 'date',
            'status' => PayrollStatus::class,
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('payroll')->logOnly(['status', 'notes', 'accrual_entry_id'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** Last day of the period (the accrual date). */
    public function periodEnd(): CarbonImmutable
    {
        return $this->period->endOfMonth()->startOfDay();
    }

    public function label(): string
    {
        return $this->period->format('Y-m');
    }

    /** @return BelongsTo<Entity, $this> */
    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    /** @return HasMany<PayrollLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PayrollLine::class);
    }

    /** @return HasMany<PayrollPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PayrollPayment::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function accrualEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'accrual_entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
