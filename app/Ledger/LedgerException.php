<?php

namespace App\Ledger;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A ledger rule refused an operation. The message is user-facing.
 */
final class LedgerException extends RuntimeException
{
    /**
     * @param  array{currency: string, date: string, bases?: list<string>}|null  $missingRate  a rate that would let the operation through (bases: currencies to quote it against, preferred first)
     */
    public function __construct(string $message, public readonly string $field = 'entry', public readonly ?array $missingRate = null)
    {
        parent::__construct($message);
    }

    public function toValidation(): ValidationException
    {
        // `missing_rate` ("RUB|2026-10-31|USD,EUR") lets the page offer to enter that rate.
        return ValidationException::withMessages([
            $this->field => $this->getMessage(),
            ...($this->missingRate !== null ? ['missing_rate' => $this->missingRate['currency'].'|'.$this->missingRate['date'].'|'.implode(',', $this->missingRate['bases'] ?? [])] : []),
        ]);
    }
}
