<?php

namespace App\Crypto;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;

final class Units
{
    /** "1500000" with 6 decimals → "1.5" */
    public static function fromBase(string $integer, int $decimals): string
    {
        $value = BigDecimal::ofUnscaledValue(BigInteger::of($integer === '' ? '0' : $integer), max(0, $decimals));

        return (string) $value->strippedOfTrailingZeros();
    }
}
