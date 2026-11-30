<?php

namespace App\Console\Commands;

use App\Ledger\ChartOfAccounts;
use App\Models\Entity;
use Illuminate\Console\Command;

class InstallChartsCommand extends Command
{
    protected $signature = 'ledger:install-charts';

    protected $description = 'Add missing default chart-of-accounts entries to every entity (idempotent)';

    public function handle(): int
    {
        Entity::query()->each(function (Entity $entity) {
            ChartOfAccounts::ensureFor($entity);
            $this->line("✓ {$entity->code}");
        });

        return self::SUCCESS;
    }
}
