<?php

namespace App\Ledger\Fx;

use Carbon\CarbonImmutable;

interface RateProvider
{
    /** Short id stored in exchange_rates.source. */
    public function source(): string;

    /**
     * EUR value of one unit per currency code, for the given day (providers
     * may return the latest fixing at or before it).
     *
     * @param  list<string>  $currencies  codes the app wants
     * @return array<string, string> code => decimal string
     */
    public function fetch(CarbonImmutable $date, array $currencies): array;
}
