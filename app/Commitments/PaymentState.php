<?php

namespace App\Commitments;

use App\Models\Commitment;
use App\Models\ExpectedPayment;
use Carbon\CarbonImmutable;

/**
 * What an expected payment means on a day. An open one whose date has
 * passed is only "overdue" when the account's data reaches past that date
 * and still nobody confirmed it (the lines themselves are not searched);
 * before that nobody can tell, so it is "unconfirmed".
 * Once the grace days are up a payment of ours is "at risk" either way:
 * waiting for the next statement would be too late.
 */
enum PaymentState: string
{
    case Upcoming = 'upcoming';
    case Due = 'due';
    case Unconfirmed = 'unconfirmed';
    case Overdue = 'overdue';
    case AtRisk = 'at_risk';
    case Paid = 'paid';
    case Skipped = 'skipped';

    /** @param  CarbonImmutable|null  $dataUntil  last day the account's data covers (AccountData) */
    public static function of(ExpectedPayment $p, Commitment $c, ?CarbonImmutable $dataUntil, CarbonImmutable $today): self
    {
        if ($p->status !== ExpectedPayment::OPEN) {
            return $p->status === ExpectedPayment::PAID ? self::Paid : self::Skipped;
        }
        if ($p->due_on->greaterThan($today)) {
            return self::Upcoming;
        }
        if ($p->due_on->isSameDay($today)) {
            return self::Due;
        }
        $graceOver = $today->greaterThanOrEqualTo($p->due_on->addDays($c->grace_days));
        if ($c->type === 'expense' && $graceOver) {
            return self::AtRisk;
        }
        // The data must reach past the day itself: that day's lines may still be coming.
        $covered = $dataUntil !== null && $dataUntil->greaterThan($p->due_on);

        // A client gets its days before it counts as late.
        return $covered && ($c->type === 'expense' || $graceOver) ? self::Overdue : self::Unconfirmed;
    }

    public function label(): string
    {
        return match ($this) {
            self::Upcoming => __('Upcoming'),
            self::Due => __('Due today'),
            self::Unconfirmed => __('Not confirmed yet'),
            self::Overdue => __('Overdue'),
            self::AtRisk => __('May be blocked'),
            self::Paid => __('Paid'),
            self::Skipped => __('Skipped'),
        };
    }

    /** Past its date and still waiting for someone. */
    public function needsAttention(): bool
    {
        return in_array($this, [self::Unconfirmed, self::Overdue, self::AtRisk], true);
    }
}
