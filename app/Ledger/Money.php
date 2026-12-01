<?php

namespace App\Ledger;

use App\Models\Currency;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;

/**
 * Exact decimal arithmetic for the ledger. Never use floats for money.
 */
final class Money
{
    /** Scale used for stored amounts and rates (numeric(38,18)). */
    public const SCALE = 18;

    /** Integer digits a numeric(38,18) column holds. */
    public const INTEGER_DIGITS = 20;

    /**
     * Whether |$value| has more than $digits integer digits (by default: too
     * large to store).
     *
     * @param  int<0, max>  $digits
     */
    public static function overflows(BigDecimal $value, int $digits = self::INTEGER_DIGITS): bool
    {
        return $value->abs()->isGreaterThanOrEqualTo(BigDecimal::ten()->power($digits));
    }

    public static function of(BigNumber|string|int $value): BigDecimal
    {
        return BigDecimal::of($value);
    }

    public static function zero(): BigDecimal
    {
        return BigDecimal::zero();
    }

    /** Round to the currency's precision (2 for EUR, 0 for JPY, 6 for USDT…). */
    public static function round(BigDecimal $value, string $currency): BigDecimal
    {
        return $value->toScale(Currency::decimalsOf($currency), RoundingMode::HalfUp);
    }

    /**
     * Round an amount of pay: cents for fiat and stablecoins (crypto keeps
     * on-chain precision for transfers, but nobody is paid 1/3 of a cent),
     * 8 places for other crypto.
     */
    public static function roundPay(BigDecimal $value, string $currency): BigDecimal
    {
        $decimals = match (Currency::kindOf($currency)) {
            'stablecoin' => 2,
            'crypto' => min(8, Currency::decimalsOf($currency)),
            default => Currency::decimalsOf($currency),
        };

        return $value->toScale($decimals, RoundingMode::HalfUp);
    }

    /** amount × rate, rounded to the target currency. */
    public static function convert(BigDecimal $amount, BigDecimal $rate, string $toCurrency): BigDecimal
    {
        return self::round($amount->multipliedBy($rate), $toCurrency);
    }

    /** Canonical string for storage (trailing zeros trimmed). */
    public static function str(BigDecimal $value): string
    {
        return (string) $value->strippedOfTrailingZeros();
    }

    public static function minorUnit(string $currency): BigDecimal
    {
        return BigDecimal::one()->withPointMovedLeft(Currency::decimalsOf($currency));
    }
}
