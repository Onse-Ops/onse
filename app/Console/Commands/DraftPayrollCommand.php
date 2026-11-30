<?php

namespace App\Console\Commands;

use App\Ledger\LedgerException;
use App\Models\Entity;
use App\Models\PayrollRun;
use App\Payroll\Payroll;
use App\Payroll\PayrollCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class DraftPayrollCommand extends Command
{
    protected $signature = 'payroll:draft {--month= : Y-m, default this month}';

    protected $description = 'Draft the month\'s payroll for every entity that has people with pay (skips existing runs)';

    public function handle(Payroll $payroll): int
    {
        $month = $this->option('month')
            ? CarbonImmutable::createFromFormat('Y-m-d', $this->option('month').'-01')
            : CarbonImmutable::today()->startOfMonth();

        $entities = Entity::query()->where('status', '!=', 'liquidated')
            // Only where someone has pay that month (no empty runs for unpaid advisors).
            ->whereIn('id', PayrollCalculator::paidEngagements($month)->select('entity_id'))
            ->get();

        foreach ($entities as $entity) {
            if (PayrollRun::query()->where('entity_id', $entity->id)->whereDate('period', $month->toDateString())->exists()) {
                continue;
            }
            try {
                $run = $payroll->draft($entity, $month, null);
                $this->info("{$entity->code}: drafted {$run->label()} ({$run->lines()->count()} people)");
            } catch (LedgerException $e) {
                $this->warn("{$entity->code}: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
