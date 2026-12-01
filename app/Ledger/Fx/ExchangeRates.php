<?php

namespace App\Ledger\Fx;

use App\Ledger\Money;
use App\Models\ExchangeRate;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Exchange-rate lookups. Rates are stored as the EUR value of one unit;
 * the rate on a day is the latest one published on or before it (within
 * LOOKBACK_DAYS — weekends and holidays have no fixing).
 */
final class ExchangeRates
{
    public const LOOKBACK_DAYS = 7;

    /** Largest manual quote accepted: units of a currency per 1 EUR. */
    public const MAX_PER_EUR = '1000000000000';

    /** A manual rate's EUR value must have at most this many integer digits. */
    private const MAX_EUR_VALUE_DIGITS = 12;

    /**
     * A finished month needs at least this many days with a published rate
     * for its average to be used; otherwise the closing rate stands in.
     */
    public const MIN_AVERAGE_DAYS = 10;

    /** @var array<string, BigDecimal> */
    private array $cache = [];

    /**
     * Units of $to for one unit of $from on $date.
     *
     * @throws MissingRateException
     */
    public function rate(string $from, string $to, DateTimeInterface|string $date): BigDecimal
    {
        if ($from === $to) {
            return BigDecimal::one();
        }

        return $this->eurValue($from, $date)->dividedBy($this->eurValue($to, $date), Money::SCALE, RoundingMode::HalfUp);
    }

    /** @throws MissingRateException */
    public function eurValue(string $currency, DateTimeInterface|string $date): BigDecimal
    {
        if ($currency === 'EUR') {
            return BigDecimal::one();
        }

        $day = CarbonImmutable::parse($date)->startOfDay();
        $key = $currency.'@'.$day->toDateString();

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $value = ExchangeRate::query()
            ->where('currency_code', $currency)
            ->whereDate('date', '<=', $day->toDateString())
            ->whereDate('date', '>=', $day->subDays(self::LOOKBACK_DAYS)->toDateString())
            ->orderByDesc('date')
            ->value('eur_value');

        if ($value === null) {
            throw new MissingRateException(__('No exchange rate for :currency on or before :date. Enter one under Exchange rates.', [
                'currency' => $currency,
                'date' => $day->toDateString(),
            ]), $currency, $day->toDateString());
        }

        return $this->cache[$key] = BigDecimal::of((string) $value);
    }

    /**
     * Units of $to for one unit of $from, averaged over $month: the mean of
     * the daily cross rates on every day either currency has a published
     * rate (the other carried forward within LOOKBACK_DAYS). The month in
     * progress averages the days so far. A finished month with fewer than
     * MIN_AVERAGE_DAYS rate days, or a month without any, uses the closing
     * rate (the month end, or today for the current month); when there is
     * no closing rate either, the average of the days it has is used.
     *
     * @return array{rate: BigDecimal, basis: 'average'|'closing', days: int}
     *
     * @throws MissingRateException
     */
    public function monthlyAverage(string $from, string $to, CarbonImmutable $month): array
    {
        if ($from === $to) {
            return ['rate' => BigDecimal::one(), 'basis' => 'average', 'days' => 0];
        }

        $today = CarbonImmutable::today();
        $start = $month->startOfMonth()->startOfDay();
        $monthEnd = $start->endOfMonth()->startOfDay();
        $end = $monthEnd->greaterThan($today) ? $today : $monthEnd;

        $series = [];
        $days = [];
        if (! $end->lessThan($start)) {
            foreach (array_unique(array_diff([$from, $to], ['EUR'])) as $currency) {
                $series[$currency] = ExchangeRate::query()
                    ->where('currency_code', $currency)
                    ->whereDate('date', '>=', $start->subDays(self::LOOKBACK_DAYS)->toDateString())
                    ->whereDate('date', '<=', $end->toDateString())
                    ->orderBy('date')
                    ->get(['date', 'eur_value'])
                    ->mapWithKeys(fn (ExchangeRate $r) => [$r->date->toDateString() => (string) $r->eur_value])
                    ->all();
                foreach (array_keys($series[$currency]) as $d) {
                    if ($d >= $start->toDateString()) {
                        $days[$d] = true;
                    }
                }
            }
        }
        ksort($days);

        $sum = BigDecimal::zero();
        $count = 0;
        foreach (array_keys($days) as $day) {
            $fromValue = $this->valueOn($series, $from, (string) $day);
            $toValue = $this->valueOn($series, $to, (string) $day);
            if ($fromValue === null || $toValue === null || $toValue->isZero()) {
                continue;
            }
            $sum = $sum->plus($fromValue->dividedBy($toValue, Money::SCALE, RoundingMode::HalfUp));
            $count++;
        }

        $finished = ! $monthEnd->greaterThan($today);
        if ($count === 0 || ($finished && $count < self::MIN_AVERAGE_DAYS)) {
            try {
                return ['rate' => $this->rate($from, $to, $end->lessThan($start) ? $today : $end), 'basis' => 'closing', 'days' => $count];
            } catch (MissingRateException $e) {
                // No rate near the month end: the few days there are still beat nothing.
                if ($count === 0) {
                    throw $e;
                }
            }
        }

        return ['rate' => $sum->dividedBy($count, Money::SCALE, RoundingMode::HalfUp), 'basis' => 'average', 'days' => $count];
    }

    public function convert(BigDecimal $amount, string $from, string $to, DateTimeInterface|string $date): BigDecimal
    {
        return Money::convert($amount, $this->rate($from, $to, $date), $to);
    }

    /**
     * The stored EUR value of one unit for a quote of "$perEur units per
     * 1 EUR", or null when the quote is not a number or the value would
     * round to zero / be absurdly large.
     */
    public static function eurValueFromPerEur(string $perEur): ?BigDecimal
    {
        try {
            $quote = BigDecimal::of(trim($perEur));
            if (! $quote->isPositive()) {
                return null;
            }
            $value = BigDecimal::one()->dividedBy($quote, Money::SCALE, RoundingMode::HalfUp);
        } catch (MathException) {
            return null;
        }

        return $value->isZero() || Money::overflows($value, self::MAX_EUR_VALUE_DIGITS) ? null : $value;
    }

    /**
     * The EUR value of $currency on $day from preloaded rows: the latest on
     * or before it within LOOKBACK_DAYS.
     *
     * @param  array<string, array<string, string>>  $series
     */
    private function valueOn(array $series, string $currency, string $day): ?BigDecimal
    {
        if ($currency === 'EUR') {
            return BigDecimal::one();
        }

        $floor = CarbonImmutable::parse($day)->subDays(self::LOOKBACK_DAYS)->toDateString();
        $found = null;
        foreach ($series[$currency] ?? [] as $date => $value) {
            if ($date > $day) {
                break;
            }
            if ($date >= $floor) {
                $found = $value;
            }
        }

        return $found !== null ? BigDecimal::of($found) : null;
    }

    public function flush(): void
    {
        $this->cache = [];
    }
}
