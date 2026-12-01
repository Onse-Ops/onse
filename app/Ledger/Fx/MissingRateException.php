<?php

namespace App\Ledger\Fx;

use RuntimeException;

/** No stored rate for `currency` within the lookback before `date` (Y-m-d). */
final class MissingRateException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $currency = null, public readonly ?string $date = null)
    {
        parent::__construct($message);
    }
}
