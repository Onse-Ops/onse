<?php

namespace App\Commitments;

use App\Models\Commitment;
use Carbon\CarbonImmutable;

/**
 * When a commitment falls due: anchor + n × interval, so the 31st goes
 * Jan 31 → Feb 28 → Mar 31 without drifting.
 */
final class Schedule
{
    public static function anchor(Commitment $c): CarbonImmutable
    {
        return $c->anchor_date ?? $c->next_date;
    }

    /** Move on to the next occurrence. */
    public static function advance(Commitment $c): void
    {
        $anchor = self::anchor($c);
        $c->anchor_date = $anchor;
        $c->occurrences++;
        $c->next_date = $anchor->addMonthsNoOverflow($c->occurrences * max(1, $c->every_months));
    }

    /** Skip to the first occurrence on or after the day, on the same schedule. */
    public static function skipTo(Commitment $c, CarbonImmutable $day): void
    {
        while ($c->next_date->lessThan($day)) {
            self::advance($c);
        }
    }

    public static function isPastEnd(Commitment $c): bool
    {
        return $c->end_date !== null && $c->next_date->greaterThan($c->end_date);
    }

    /** Past its end date: finished. */
    public static function finishIfPastEnd(Commitment $c): void
    {
        if (self::isPastEnd($c)) {
            $c->is_active = false;
        }
    }

    /**
     * The dates it falls due from its next one up to and including the day.
     *
     * @return list<CarbonImmutable>
     */
    public static function until(Commitment $c, CarbonImmutable $day): array
    {
        $anchor = self::anchor($c);
        $every = max(1, $c->every_months);
        $dates = [];
        for ($k = $c->occurrences, $d = $c->next_date; $d->lte($day); $k++, $d = $anchor->addMonthsNoOverflow($k * $every)) {
            if ($c->end_date !== null && $d->greaterThan($c->end_date)) {
                break;
            }
            $dates[] = $d;
        }

        return $dates;
    }

    /**
     * New interval, same day of month: a month-end commitment (31st) stays at
     * month end. Finds an earlier date on the original day from which the new
     * interval reaches the current next date (Aug 31 + 6 months = Feb 28, so
     * quarterly continues May 31); otherwise the next date is the anchor.
     */
    public static function reanchor(Commitment $c): void
    {
        $day = self::anchor($c)->day;
        $months = max(1, $c->every_months);
        $next = $c->next_date;
        for ($k = 1; $k <= 12; $k++) {
            $month = $next->startOfMonth()->subMonths($k * $months);
            if ($month->daysInMonth < $day) {
                continue;
            }
            $anchor = $month->setDay($day);
            if ($anchor->addMonthsNoOverflow($k * $months)->isSameDay($next)) {
                [$c->anchor_date, $c->occurrences] = [$anchor, $k];

                return;
            }
        }
        [$c->anchor_date, $c->occurrences] = [$next, 0];
    }
}
