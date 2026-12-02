<?php

namespace App\Ledger\Reports;

/** Posted debit and credit of one account of one entity in one month (functional currency). */
final readonly class MonthlySum
{
    public function __construct(
        public int $entity_id,
        public int $account_id,
        public string $month,
        public string $debit,
        public string $credit,
        public int $entries,
    ) {}
}
