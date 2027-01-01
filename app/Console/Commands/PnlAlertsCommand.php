<?php

namespace App\Console\Commands;

use App\Enums\BudgetStatus;
use App\Enums\Permission;
use App\Ledger\Money;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\PnlLine;
use App\Models\User;
use App\Modules\Module;
use App\Notifications\BudgetOverrun;
use App\Pnl\PnlReport;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Daily: cost lines over an approved budget by more than the threshold in
 * this or last month notify the owner and finance (once per line and month).
 */
class PnlAlertsCommand extends ModuleCommand
{
    protected $signature = 'pnl:alerts';

    protected $description = 'Notify about P&L cost lines over budget';

    public function module(): Module
    {
        return Module::Budgets;
    }

    public function handle(PnlReport $report): int
    {
        $threshold = BigDecimal::of((string) Settings::get('budget_alert_percent', config('pnl.alert_percent')));
        $today = CarbonImmutable::today();
        $lines = PnlLine::query()->where('kind', 'line')->where('type', 'expense')->get()->keyBy('id');
        $users = User::query()->humans()->where('is_active', true)->get();

        foreach ([$today->subMonthNoOverflow()->startOfMonth(), $today->startOfMonth()] as $month) {
            foreach (Entity::query()->where('status', '!=', 'liquidated')->get() as $entity) {
                // The approved budget of this entity's fiscal year.
                $version = BudgetVersion::query()->where('year', PnlReport::fiscalYear((int) $entity->fiscal_year_start_month, $month))
                    ->whereIn('status', [BudgetStatus::Approved->value, BudgetStatus::Locked->value])->orderByDesc('id')->first();
                if ($version === null) {
                    continue;
                }

                try {
                    $this->alertEntity($report, $entity, $version, $month, $lines, $threshold, $users);
                } catch (\Throwable $e) {
                    // One failing entity (e.g. mail) must not stop the others; it is retried tomorrow.
                    report($e);
                    $this->warn("{$entity->code}: {$e->getMessage()}");
                }
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, PnlLine>  $lines
     * @param  Collection<int, User>  $users
     */
    private function alertEntity(PnlReport $report, Entity $entity, BudgetVersion $version, CarbonImmutable $month, $lines, BigDecimal $threshold, $users): void
    {
        $set = collect([$entity]);
        $actual = $report->totalsByLine($report->actuals($set, $month, $month->endOfMonth(), false), $entity->functional_currency);
        $budget = $report->totalsByLine($report->budget($version, $set, $month, $month->endOfMonth()), $entity->functional_currency);
        $already = DB::table('pnl_alerts')->where('budget_version_id', $version->id)->where('entity_id', $entity->id)->whereDate('month', $month->toDateString())->pluck('pnl_line_id')->all();
        $over = [];
        $rows = [];

        foreach ($lines as $id => $line) {
            $b = ($budget[$id] ?? BigDecimal::zero())->negated(); // costs as positive
            $a = ($actual[$id] ?? BigDecimal::zero())->negated();
            if (in_array($id, $already, true) || ! $b->isPositive() || ! $a->isGreaterThan($b->multipliedBy(BigDecimal::one()->plus($threshold->dividedBy(100, 6, RoundingMode::HalfUp))))) {
                continue;
            }
            $rows[] = ['budget_version_id' => $version->id, 'entity_id' => $entity->id, 'pnl_line_id' => $id, 'month' => $month->toDateString(), 'actual' => Money::str($a), 'budget' => Money::str($b), 'created_at' => now(), 'updated_at' => now()];
            $over[] = [
                'line' => $line->label(),
                'actual' => (string) Money::round($a, $entity->functional_currency),
                'budget' => (string) Money::round($b, $entity->functional_currency),
                'percent' => (string) $a->minus($b)->multipliedBy(100)->dividedBy($b, 0, RoundingMode::HalfUp),
            ];
        }
        if ($over === []) {
            return;
        }

        $recipients = $users->filter(fn (User $u) => $u->can(Permission::FinanceApprove->value, $entity));
        $url = route('pnl.index', ['entity' => $entity->id, 'year' => $month->year, 'month' => $month->month]);
        Notification::send($recipients, new BudgetOverrun($entity->code, $month->format('Y-m'), $entity->functional_currency, $over, $url));
        // Recorded only once sent, so a failed mail is retried.
        DB::table('pnl_alerts')->insertOrIgnore($rows);
        $this->info("{$entity->code} {$month->format('Y-m')}: ".count($over).' line(s) over budget');
    }
}
