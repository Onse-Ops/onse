<?php

namespace App\Payroll;

use App\Enums\PayrollStatus;
use App\Ledger\Money;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\PayrollRun;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Pay records that a submitted or approved payroll was calculated from are
 * history: the run (or its posted accrual) depends on them, so the record may
 * not disappear or change underneath it. A line stores only one compensation
 * id per currency, so usage is found by period: a submitted / approved / paid
 * run of the engagement's entity with a line of that engagement in that
 * currency, in a month the record overlaps.
 *
 * Pay edits and payroll approval serialise on the engagement row (lock()).
 */
final class CompensationUsage
{
    private const POSTED = [PayrollStatus::Approved, PayrollStatus::Paid];

    /**
     * Lock the engagement's row for this transaction: pay changes of it and
     * approving a payroll that pays it wait for each other.
     */
    public static function lock(int $engagementId): void
    {
        Engagement::query()->whereKey($engagementId)->lockForUpdate()->first(['id']);
    }

    /**
     * First days of the posted payroll months this record was (or would have
     * been) used in.
     *
     * @return list<CarbonImmutable>
     */
    public static function postedMonths(Compensation $compensation): array
    {
        return self::months($compensation, self::POSTED);
    }

    /**
     * First days of the months of submitted (awaiting approval) payrolls this
     * record is used in.
     *
     * @return list<CarbonImmutable>
     */
    public static function submittedMonths(Compensation $compensation): array
    {
        return self::months($compensation, [PayrollStatus::Submitted]);
    }

    /** Refuse deleting a record a submitted or posted payroll was calculated from. */
    public static function assertDeletable(Compensation $compensation): void
    {
        if (($submitted = self::submittedMonths($compensation)) !== []) {
            throw ValidationException::withMessages(['compensation' => self::submittedMessage($submitted)]);
        }
        if (self::postedMonths($compensation) !== []) {
            throw ValidationException::withMessages(['compensation' => __('This pay was used in payroll. Set an end date instead.')]);
        }
    }

    /**
     * Refuse changing what a submitted or posted payroll was calculated from.
     * Only the end date may move, and not into a month that was paid with
     * this record (nor within a submitted month at all).
     *
     * @param  array<string, mixed>  $data  validated compensation input
     */
    public static function assertUpdatable(Compensation $compensation, array $data): void
    {
        $changed = ! Money::of($compensation->amount)->isEqualTo(Money::of((string) $data['amount']))
            || $compensation->currency_code !== $data['currency_code']
            || $compensation->period->value !== $data['period']
            || $compensation->is_gross !== (bool) $data['is_gross']
            || $compensation->effective_from->toDateString() !== $data['effective_from'];
        $oldTo = $compensation->effective_to?->toDateString();
        $newTo = $data['effective_to'] ?? null;

        // A submitted run waits for approval with exactly these amounts.
        $submitted = array_values(array_filter(self::submittedMonths($compensation), function (CarbonImmutable $m) use ($changed, $oldTo, $newTo) {
            $end = $m->endOfMonth()->toDateString();

            return $changed || min($oldTo ?? $end, $end) !== min($newTo ?? $end, $end);
        }));
        if ($submitted !== []) {
            throw ValidationException::withMessages(['compensation' => self::submittedMessage($submitted)]);
        }

        $months = self::postedMonths($compensation);
        if ($months === []) {
            return;
        }
        $list = implode(', ', array_map(fn (CarbonImmutable $m) => $m->format('Y-m'), $months));

        if ($changed) {
            throw ValidationException::withMessages(['compensation' => __('This pay was used in approved payroll (:months). Set an end date and add the new pay instead of changing it.', ['months' => $list])]);
        }

        if ($newTo === null) {
            return;
        }
        // The days already paid with this record must stay covered.
        $lastUsed = end($months)->endOfMonth()->toDateString();
        $needed = $oldTo !== null && $oldTo < $lastUsed ? $oldTo : $lastUsed;
        if ($newTo < $needed) {
            throw ValidationException::withMessages(['effective_to' => __('This pay was used in approved payroll up to :date. The end date cannot be earlier.', ['date' => $needed])]);
        }
    }

    /** @param list<CarbonImmutable> $months */
    private static function submittedMessage(array $months): string
    {
        return __('This pay is used in the payroll for :months, which is waiting for approval. Return that payroll to draft (or reopen it) first.', [
            'months' => implode(', ', array_map(fn (CarbonImmutable $m) => $m->format('Y-m'), $months)),
        ]);
    }

    /**
     * @param  list<PayrollStatus>  $statuses
     * @return list<CarbonImmutable>
     */
    private static function months(Compensation $compensation, array $statuses): array
    {
        $from = $compensation->effective_from->toDateString();
        $to = $compensation->effective_to?->toDateString();

        $months = PayrollRun::query()
            ->where('entity_id', $compensation->engagement->entity_id)
            ->whereIn('status', array_map(fn (PayrollStatus $s) => $s->value, $statuses))
            ->whereHas('lines', fn ($q) => $q->where('engagement_id', $compensation->engagement_id)->where('currency_code', $compensation->currency_code))
            ->orderBy('period')
            ->get(['id', 'period'])
            ->map(fn (PayrollRun $r) => $r->period->startOfMonth()->startOfDay())
            ->filter(fn (CarbonImmutable $m) => $m->endOfMonth()->toDateString() >= $from && ($to === null || $m->toDateString() <= $to))
            ->all();

        return array_values($months);
    }
}
