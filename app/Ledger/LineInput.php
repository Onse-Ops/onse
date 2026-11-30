<?php

namespace App\Ledger;

use App\Models\GlAccount;
use Brick\Math\BigDecimal;

/**
 * One line to post: `amount` (> 0) of `currency` on the debit or credit side
 * of `account`; `rate` converts one unit of `currency` to the entity's
 * functional currency.
 */
final readonly class LineInput
{
    public function __construct(
        public GlAccount $account,
        public bool $debit,
        public string $currency,
        public BigDecimal $amount,
        public BigDecimal $rate,
        public ?int $counterpartyId = null,
        public ?string $description = null,
        /** Exact functional amount, when known (e.g. the FX balancing line). */
        public ?BigDecimal $functional = null,
        /** Person sub-ledger (e.g. salaries payable per person). */
        public ?int $personId = null,
    ) {}
}
