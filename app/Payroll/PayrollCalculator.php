<?php

namespace App\Payroll;

use App\Enums\CompensationPeriod;
use App\Enums\EngagementStatus;
use App\Enums\EngagementType;
use App\Ledger\Money;
use App\Models\Compensation;
use App\Models\Engagement;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Drafts the base pay of one engagement for a month from its compensation
 * history, prorated by calendar days for starts, ends and mid-month changes.
 * Hourly, daily and per-deliverable pay cannot be known in advance: those
 * lines are drafted with a zero base and a note to enter the amount.
 * Amounts are the actual agreed pay: FTE never scales them.
 */
final class PayrollCalculator
{
    /**
     * Engagements that can be paid in a month: overlapping it, and not marked
     * ended without an end date (an ended engagement with an end date is
     * still paid up to that date).
     *
     * @return Builder<Engagement>
     */
    public static function payableEngagements(CarbonImmutable $month): Builder
    {
        return Engagement::query()
            ->overlapping($month->startOfMonth(), $month->endOfMonth())
            ->where(fn (Builder $q) => $q->where('status', '!=', EngagementStatus::Ended->value)->orWhereNotNull('end_date'));
    }

    /**
     * Payable engagements with pay in force at some point of the month.
     *
     * @return Builder<Engagement>
     */
    public static function paidEngagements(CarbonImmutable $month): Builder
    {
        $start = $month->startOfMonth()->toDateString();
        $end = $month->endOfMonth()->toDateString();

        return self::payableEngagements($month)->whereHas('compensations', fn (Builder $q) => $q
            ->whereDate('effective_from', '<=', $end)
            ->where(fn (Builder $w) => $w->whereNull('effective_to')->orWhereDate('effective_to', '>=', $start)));
    }

    /**
     * needs_input: someone has to look at it (hand-entered pay or net-agreed);
     * entry_required: some of the month's pay is hourly, daily or per
     * deliverable, so an amount must be entered (or the month confirmed empty).
     *
     * @return list<array{currency: string, base: BigDecimal, compensation_id: int|null, payout_method: string, kind: string, calculation: string, needs_input: bool, entry_required: bool}>
     */
    public function forEngagement(Engagement $engagement, CarbonImmutable $month): array
    {
        $monthStart = $month->startOfMonth()->startOfDay();
        $monthEnd = $month->endOfMonth()->startOfDay();
        $daysInMonth = $monthStart->daysInMonth;
        $engStart = CarbonImmutable::parse($engagement->start_date)->startOfDay();
        $engEnd = $engagement->end_date ? CarbonImmutable::parse($engagement->end_date)->startOfDay() : null;
        $kind = $engagement->type === EngagementType::Contractor ? 'contractor' : 'salary';

        $compensations = $engagement->compensations()->getQuery()->reorder()
            ->whereDate('effective_from', '<=', $monthEnd->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $monthStart->toDateString()))
            ->orderBy('effective_from')
            ->get();

        /** @var array<string, array{currency: string, base: BigDecimal, compensation_id: int|null, payout_method: string, kind: string, calculation: list<string>, needs_input: bool, entry_required: bool}> $byCurrency */
        $byCurrency = [];

        foreach ($compensations as $c) {
            /** @var Compensation $c */
            $from = $this->max($monthStart, CarbonImmutable::parse($c->effective_from)->startOfDay(), $engStart);
            $to = $this->min($monthEnd, $c->effective_to ? CarbonImmutable::parse($c->effective_to)->startOfDay() : $monthEnd, $engEnd ?? $monthEnd);
            if ($from->greaterThan($to)) {
                continue;
            }

            $currency = $c->currency_code;
            $byCurrency[$currency] ??= ['currency' => $currency, 'base' => BigDecimal::zero(), 'compensation_id' => null, 'payout_method' => $c->payout_method, 'kind' => $kind, 'calculation' => [], 'needs_input' => false, 'entry_required' => false];
            $row = &$byCurrency[$currency];
            $row['compensation_id'] = $c->id;
            if (! $c->is_gross) {
                // Agreed as net: the base is that net; the gross-up is manual.
                $row['needs_input'] = true;
                $row['calculation'][] = 'agreed as net pay: add the withholdings to the base and as deductions';
            }
            $row['payout_method'] = $c->payout_method;
            $amount = (string) Money::of($c->amount)->strippedOfTrailingZeros();

            if (! $c->period->isFixedMonthly()) {
                $row['needs_input'] = true;
                $row['entry_required'] = true;
                $row['calculation'][] = "{$amount} {$currency} {$this->periodText($c->period)}: enter the amount for this month";
                unset($row);

                continue;
            }

            $monthly = $c->period === CompensationPeriod::Annual
                ? Money::of($c->amount)->dividedBy(12, Money::SCALE, RoundingMode::HalfUp)
                : Money::of($c->amount);
            $days = (int) $from->diffInDays($to) + 1;

            if ($days === $daysInMonth) {
                $row['base'] = $row['base']->plus($monthly);
                $row['calculation'][] = "{$amount} {$currency} {$this->periodText($c->period)}, full month";
            } else {
                $row['base'] = $row['base']->plus($monthly->multipliedBy($days)->dividedBy($daysInMonth, Money::SCALE, RoundingMode::HalfUp));
                $row['calculation'][] = "{$amount} {$currency} {$this->periodText($c->period)} × {$days}/{$daysInMonth} days ({$from->toDateString()} – {$to->toDateString()})";
            }
            unset($row);
        }

        // Pay records are the actual agreed pay: FTE is informational only.
        $fte = Money::of((string) $engagement->fte);
        $fteNote = $fte->isEqualTo(1) ? [] : ["actual agreed pay (FTE {$fte->strippedOfTrailingZeros()} not applied)"];

        return array_values(array_map(fn (array $r) => [
            ...$r,
            'base' => Money::roundPay($r['base'], $r['currency']),
            'calculation' => implode('; ', [...$r['calculation'], ...$fteNote]),
        ], $byCurrency));
    }

    /**
     * Whether this engagement's line in this currency has pay that must be
     * entered by hand (an hourly, daily or per-deliverable part), even when
     * another part of the month is calculated.
     */
    public function needsInput(Engagement $engagement, CarbonImmutable $month, string $currency): bool
    {
        foreach ($this->forEngagement($engagement, $month) as $row) {
            if ($row['currency'] === $currency) {
                return $row['entry_required'];
            }
        }

        return false;
    }

    private function periodText(CompensationPeriod $period): string
    {
        return match ($period) {
            CompensationPeriod::Monthly => 'per month',
            CompensationPeriod::Annual => 'per year',
            CompensationPeriod::Hourly => 'per hour',
            CompensationPeriod::Daily => 'per day',
            CompensationPeriod::PerDeliverable => 'per deliverable',
        };
    }

    private function max(CarbonImmutable ...$dates): CarbonImmutable
    {
        return array_reduce($dates, fn (?CarbonImmutable $c, CarbonImmutable $d) => $c === null || $d->greaterThan($c) ? $d : $c);
    }

    private function min(CarbonImmutable ...$dates): CarbonImmutable
    {
        return array_reduce($dates, fn (?CarbonImmutable $c, CarbonImmutable $d) => $c === null || $d->lessThan($c) ? $d : $c);
    }
}
