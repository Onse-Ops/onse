<?php

namespace App\Pnl;

/**
 * One month of one P&L line of one entity: contribution to profit
 * (income +, cost −) in the entity's functional currency.
 */
final readonly class PnlAmount
{
    public function __construct(
        public int $entity_id,
        public ?int $line_id,
        public string $month, // Y-m
        public string $net,
        public string $currency,
    ) {}
}
