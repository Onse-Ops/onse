<?php

namespace App\Ledger;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * A ledger rule refused an operation. The message is user-facing.
 */
final class LedgerException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'entry')
    {
        parent::__construct($message);
    }

    public function toValidation(): ValidationException
    {
        return ValidationException::withMessages([$this->field => $this->getMessage()]);
    }
}
