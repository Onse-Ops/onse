<?php

namespace App\Equity;

use App\Ledger\LedgerException;
use App\Models\EquityEvent;
use App\Models\EquityGrant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Vesting of a grant: nothing before the cliff, then whole vesting periods
 * (frequency) pro rata, capped at the total. Shares round down; the last
 * period vests the remainder. Cancellation stops vesting on that day.
 */
final class Vesting
{
    public function vested(EquityGrant $grant, CarbonImmutable $asOf): int
    {
        $end = $grant->cancelled_on !== null && $grant->cancelled_on->lessThan($asOf) ? $grant->cancelled_on : $asOf;

        return $this->vestedAtMonth($grant, $this->monthsElapsed($grant->vesting_start, $end));
    }

    /**
     * Whole months from $start to $end, counting a month as complete on the
     * same day of month — or its last day when shorter (Jan 31 → Feb 28).
     */
    public function monthsElapsed(CarbonImmutable $start, CarbonImmutable $end): int
    {
        if ($end->lessThan($start)) {
            return -1;
        }
        $months = ($end->year - $start->year) * 12 + $end->month - $start->month;
        if ($start->addMonthsNoOverflow($months)->greaterThan($end)) {
            $months--;
        }

        return $months;
    }

    /** Vested shares after $months: the cliff portion, then each full period. */
    private function vestedAtMonth(EquityGrant $grant, int $months): int
    {
        if ($months < 0 || $months < $grant->cliff_months) {
            return 0;
        }
        if ($grant->total_months <= 0 || $months >= $grant->total_months) {
            return $grant->quantity;
        }
        $frequency = max(1, $grant->frequency_months);
        $vestedMonths = max($grant->cliff_months, intdiv($months, $frequency) * $frequency);

        return intdiv($grant->quantity * $vestedMonths, $grant->total_months);
    }

    public function exercised(EquityGrant $grant): int
    {
        return (int) $grant->events->where('type', 'exercise')->sum('quantity');
    }

    /**
     * @return array{vested: int, unvested: int, exercised: int, exercisable: int, forfeited: int}
     */
    public function summary(EquityGrant $grant, CarbonImmutable $asOf): array
    {
        $vested = $this->vested($grant, $asOf);
        $exercised = $this->exercised($grant);
        $cancelled = $grant->cancelled_on !== null && ! $grant->cancelled_on->greaterThan($asOf);

        return [
            'vested' => $vested,
            'unvested' => $cancelled ? 0 : $grant->quantity - $vested,
            'exercised' => $exercised,
            'exercisable' => in_array($grant->type, ['options', 'phantom'], true) ? max(0, $vested - $exercised) : 0,
            'forfeited' => $cancelled ? $grant->quantity - $vested : 0,
        ];
    }

    /**
     * Each vesting date with the cumulative vested amount: the cliff, every
     * period after it, and the final date.
     *
     * @return list<array{date: string, vested: int}>
     */
    public function schedule(EquityGrant $grant): array
    {
        $frequency = max(1, $grant->frequency_months);
        $total = max(0, $grant->total_months);
        $months = [$grant->cliff_months, $total];
        for ($m = $frequency; $m < $total; $m += $frequency) {
            if ($m > $grant->cliff_months) {
                $months[] = $m;
            }
        }
        $months = array_values(array_unique(array_filter($months, fn (int $m) => $m <= max($total, $grant->cliff_months))));
        sort($months);

        $rows = [];
        $last = -1;
        foreach ($months as $m) {
            $date = $grant->vesting_start->addMonthsNoOverflow($m);
            if ($grant->cancelled_on !== null && $date->greaterThan($grant->cancelled_on)) {
                break;
            }
            $vested = $this->vestedAtMonth($grant, $m);
            if ($vested !== $last && $vested > 0) {
                $rows[] = ['date' => $date->toDateString(), 'vested' => $vested];
                $last = $vested;
            }
        }

        return $rows;
    }

    /** Record an exercise (options) after checking it is vested. */
    public function exercise(EquityGrant $grant, int $quantity, CarbonImmutable $date, ?string $notes, ?int $userId): EquityEvent
    {
        return DB::transaction(function () use ($grant, $quantity, $date, $notes, $userId) {
            /** @var EquityGrant $grant */
            $grant = EquityGrant::query()->with('events')->whereKey($grant->id)->lockForUpdate()->firstOrFail();
            if (! in_array($grant->type, ['options', 'phantom'], true)) {
                throw new LedgerException(__('Only options can be exercised.'), 'quantity');
            }
            if ($date->greaterThan(CarbonImmutable::today()) || $date->lessThan($grant->grant_date)) {
                throw new LedgerException(__('Exercise on a date between the grant date and today.'), 'date');
            }
            $available = $this->vested($grant, $date) - $this->exercised($grant);
            if ($quantity <= 0 || $quantity > $available) {
                throw new LedgerException(__('Only :n vested options are available on that date.', ['n' => $available]), 'quantity');
            }

            return $grant->events()->create(['type' => 'exercise', 'date' => $date->toDateString(), 'quantity' => $quantity, 'notes' => $notes, 'created_by' => $userId]);
        });
    }

    public function cancel(EquityGrant $grant, CarbonImmutable $date, ?string $notes, ?int $userId): void
    {
        DB::transaction(function () use ($grant, $date, $notes, $userId) {
            /** @var EquityGrant $grant */
            $grant = EquityGrant::query()->whereKey($grant->id)->lockForUpdate()->firstOrFail();
            if ($grant->cancelled_on !== null) {
                throw new LedgerException(__('This grant is already cancelled.'), 'date');
            }
            if ($date->lessThan($grant->grant_date)) {
                throw new LedgerException(__('Cancel on or after the grant date.'), 'date');
            }
            if ($date->greaterThan(CarbonImmutable::today())) {
                throw new LedgerException(__('The cancellation date cannot be in the future.'), 'date');
            }
            $grant->load('events');
            $lastExercise = $grant->events->where('type', 'exercise')->max('date');
            if ($lastExercise !== null && $date->lessThan($lastExercise)) {
                throw new LedgerException(__('Cancel on or after the last exercise (:date).', ['date' => CarbonImmutable::parse($lastExercise)->toDateString()]), 'date');
            }
            $grant->cancelled_on = $date;
            $grant->save();
            $forfeited = $grant->quantity - $this->vested($grant, $date);
            $grant->events()->create(['type' => 'cancel', 'date' => $date->toDateString(), 'quantity' => $forfeited, 'notes' => $notes, 'created_by' => $userId]);
            activity('equity')->causedBy($userId)->performedOn($grant)->event('cancelled')
                ->withProperties(['date' => $date->toDateString(), 'forfeited' => $forfeited, 'notes' => $notes])->log('cancelled');
        });
    }
}
