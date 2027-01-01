<?php

namespace App\Console\Commands;

use App\Commitments\PaymentAlerts;
use App\Modules\Module;

/** Daily, after commitments:run: what must be paid, may be blocked, expires or renews. */
class PaymentAlertsCommand extends ModuleCommand
{
    protected $signature = 'payments:alerts';

    protected $description = 'Email urgent payment warnings, the daily digest, expiring cards and renewals';

    public function module(): Module
    {
        return Module::Commitments;
    }

    public function handle(PaymentAlerts $alerts): int
    {
        $this->line("{$alerts->urgent()} urgent payments, {$alerts->cards()} cards, {$alerts->renewals()} renewals, {$alerts->digests()} digests.");

        return self::SUCCESS;
    }
}
