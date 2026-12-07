<?php

namespace App\People\TimeOff;

use App\Models\Entity;
use App\Models\Holiday;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * A company's working days: its work week minus its holidays. Leave is
 * counted in these days, so a week off is 5 days, not 7.
 */
final class WorkCalendar
{
    /** @return list<int> ISO weekdays worked */
    public static function workWeek(Entity $entity): array
    {
        $days = array_values(array_filter(array_map('intval', $entity->work_week ?? []), fn (int $d) => $d >= 1 && $d <= 7));

        return $days !== [] ? $days : [1, 2, 3, 4, 5];
    }

    /**
     * Holidays falling in [from, to], recurring ones placed in each year.
     *
     * @return array<string, string> Y-m-d => name
     */
    public static function holidays(int $entityId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        $rows = Holiday::query()->where('entity_id', $entityId)
            ->where(fn ($q) => $q->where('recurring', true)->orWhereBetween('date', [$from->toDateString(), $to->toDateString()]))
            ->whereDate('date', '<=', $to->toDateString())
            ->get();
        foreach ($rows as $holiday) {
            for ($year = $from->year; $year <= $to->year; $year++) {
                $day = $holiday->dayIn($year);
                if ($day !== null && $day->betweenIncluded($from, $to)) {
                    $out[$day->toDateString()] = $holiday->name;
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Working days in [from, to]; a half day at either end counts 0.5.
     * A single half day is 0.5 whichever half.
     */
    public static function days(Entity $entity, CarbonImmutable $from, CarbonImmutable $to, bool $startHalf = false, bool $endHalf = false): BigDecimal
    {
        if ($to->lt($from)) {
            return BigDecimal::zero();
        }
        $week = self::workWeek($entity);
        $holidays = self::holidays($entity->id, $from, $to);
        $working = fn (CarbonImmutable $d): bool => in_array($d->dayOfWeekIso, $week, true) && ! isset($holidays[$d->toDateString()]);

        $count = BigDecimal::zero();
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            if ($working($d)) {
                $count = $count->plus(1);
            }
        }
        if ($from->isSameDay($to)) {
            return $working($from) && ($startHalf || $endHalf) ? BigDecimal::of('0.5') : $count;
        }
        if ($startHalf && $working($from)) {
            $count = $count->minus('0.5');
        }
        if ($endHalf && $working($to)) {
            $count = $count->minus('0.5');
        }

        return $count;
    }
}
