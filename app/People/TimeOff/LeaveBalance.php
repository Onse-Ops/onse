<?php

namespace App\People\TimeOff;

use App\Enums\TimeOffStatus;
use App\Enums\TimeOffType;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\TimeOffRequest;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Vacation days a person has in a company for a calendar year: the yearly
 * allowance (their engagement's, else the company's), prorated to the part
 * of the year they work there and rounded to half days, plus what is carried
 * over from last year (up to the company's limit), minus what is taken.
 */
final class LeaveBalance
{
    /**
     * Null when the company doesn't track leave or they don't work there that year.
     *
     * @return array{year: int, allowance: string, carriedOver: string, taken: string, requested: string, remaining: string}|null
     */
    public static function for(Person $person, Entity $entity, int $year): ?array
    {
        $allowance = self::allowance($person, $entity, $year);
        if ($allowance === null) {
            return null;
        }

        $carried = BigDecimal::zero();
        $previous = self::allowance($person, $entity, $year - 1);
        if ($previous !== null) {
            $unused = $previous->minus(self::used($person, $entity, $year - 1, TimeOffStatus::Approved));
            $carried = BigDecimal::max(BigDecimal::zero(), BigDecimal::min($unused, BigDecimal::of((string) $entity->leave_carry_over_days)));
        }
        $taken = self::used($person, $entity, $year, TimeOffStatus::Approved);
        $requested = self::used($person, $entity, $year, TimeOffStatus::Requested);
        $s = fn (BigDecimal $v): string => (string) $v->toScale(1, RoundingMode::HalfUp);

        return [
            'year' => $year,
            'allowance' => $s($allowance),
            'carriedOver' => $s($carried),
            'taken' => $s($taken),
            'requested' => $s($requested),
            'remaining' => $s($allowance->plus($carried)->minus($taken)->minus($requested)),
        ];
    }

    /** The prorated yearly allowance, or null (not tracked / not working there). */
    private static function allowance(Person $person, Entity $entity, int $year): ?BigDecimal
    {
        $start = CarbonImmutable::create($year, 1, 1);
        $end = CarbonImmutable::create($year, 12, 31);
        $engagements = Engagement::query()->where('person_id', $person->id)->where('entity_id', $entity->id)->overlapping($start, $end)->orderBy('start_date')->get();
        if ($engagements->isEmpty()) {
            return null;
        }
        $annual = $engagements->last()->annual_leave_days ?? $entity->annual_leave_days;
        if ($annual === null) {
            return null;
        }

        $days = 0;
        foreach ($engagements as $e) {
            $from = $e->start_date->max($start);
            $to = ($e->end_date ?? $end)->min($end);
            $days += max(0, (int) $from->diffInDays($to) + 1);
        }
        $share = BigDecimal::of(min($days, $start->daysInYear))->dividedBy($start->daysInYear, 12, RoundingMode::HalfUp);

        // Half days: ×2, round, ÷2.
        return BigDecimal::of((string) $annual)->multipliedBy($share)->multipliedBy(2)
            ->toScale(0, RoundingMode::HalfUp)->dividedBy(2, 1);
    }

    /** Vacation days in a year with this status (a request across New Year counts its days in each). */
    private static function used(Person $person, Entity $entity, int $year, TimeOffStatus $status): BigDecimal
    {
        $start = CarbonImmutable::create($year, 1, 1);
        $end = CarbonImmutable::create($year, 12, 31);

        return TimeOffRequest::query()->where('person_id', $person->id)->where('entity_id', $entity->id)
            ->where('type', TimeOffType::Vacation->value)->where('status', $status->value)->overlapping($start, $end)->get()
            ->reduce(function (BigDecimal $sum, TimeOffRequest $r) use ($entity, $start, $end) {
                if ($r->start_date->year === $r->end_date->year) {
                    return $sum->plus((string) $r->days);
                }
                $from = $r->start_date->max($start);
                $to = $r->end_date->min($end);

                return $sum->plus(WorkCalendar::days($entity, $from, $to, $r->start_half && $from->isSameDay($r->start_date), $r->end_half && $to->isSameDay($r->end_date)));
            }, BigDecimal::zero());
    }
}
