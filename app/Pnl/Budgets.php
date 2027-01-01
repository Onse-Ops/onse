<?php

namespace App\Pnl;

use App\Audit\Audit;
use App\Enums\BudgetStatus;
use App\Enums\EngagementType;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Models\BudgetAmount;
use App\Models\BudgetVersion;
use App\Models\Currency;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\PnlLine;
use App\Models\User;
use App\Payroll\PayrollCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Budget versions and their grid (PRD §8.2). Amounts are per entity, P&L
 * line and month, in the entity's functional currency, entered as positive
 * income or cost. A fiscal year is named by the calendar year it starts in.
 */
final class Budgets
{
    public function __construct(
        private readonly OperationSupport $support,
        private readonly PnlReport $report,
        private readonly PayrollCalculator $payroll,
        private readonly ExchangeRates $rates,
    ) {}

    /** @return list<CarbonImmutable> the 12 months of $entity's fiscal year $year */
    public function months(Entity $entity, int $year): array
    {
        $start = CarbonImmutable::create($year, max(1, min(12, (int) $entity->fiscal_year_start_month)), 1)->startOfDay();

        return array_map(fn (int $i) => $start->addMonths($i), range(0, 11));
    }

    public function create(int $year, string $name, User $user, ?BudgetVersion $copyFrom = null): BudgetVersion
    {
        return DB::transaction(function () use ($year, $name, $user, $copyFrom) {
            if (BudgetVersion::query()->where('year', $year)->where('name', $name)->exists()) {
                throw new LedgerException(__('A budget with this name already exists for :year.', ['year' => $year]), 'name');
            }
            $version = new BudgetVersion(['year' => $year, 'name' => $name]);
            $version->created_by = $user->id;
            $version->save();

            if ($copyFrom !== null) {
                $shift = $year - $copyFrom->year;
                foreach ($copyFrom->amounts()->get() as $a) {
                    $version->amounts()->create([
                        'entity_id' => $a->entity_id, 'pnl_line_id' => $a->pnl_line_id,
                        'month' => $a->month->addYears($shift)->toDateString(), 'amount' => $a->amount,
                    ]);
                }
            }

            return $version;
        });
    }

    /**
     * Save edited cells: [line_id][Y-m] => amount ('' clears).
     *
     * @param  array<int|string, array<string, mixed>>  $cells
     */
    public function save(BudgetVersion $version, Entity $entity, array $cells): void
    {
        DB::transaction(function () use ($version, $entity, $cells) {
            $this->assertDraft($version);
            $months = collect($this->months($entity, $version->year))->map->format('Y-m')->all();
            $lines = PnlLine::query()->where('kind', 'line')->pluck('id')->all();

            foreach ($cells as $lineId => $byMonth) {
                if (! in_array((int) $lineId, $lines, true)) {
                    throw new LedgerException(__('Budget P&L lines, not subtotals.'), 'cells');
                }
                foreach ($byMonth as $month => $value) {
                    if (! in_array($month, $months, true)) {
                        throw new LedgerException(__(':month is outside this budget year.', ['month' => $month]), 'cells');
                    }
                    $amount = blank($value) ? null : $this->support->amount($value, "cells.{$lineId}.{$month}", $entity->functional_currency);
                    $this->put($version, $entity, (int) $lineId, $month, $amount);
                }
            }
            Audit::log('budget_saved', $version, ['entity_id' => $entity->id, 'lines' => count($cells)]);
        });
    }

    /** Spread an annual figure evenly (the rounding remainder goes to the last month). */
    public function spread(BudgetVersion $version, Entity $entity, int $lineId, mixed $annual): void
    {
        DB::transaction(function () use ($version, $entity, $lineId, $annual) {
            $this->assertDraft($version);
            $total = $this->support->amount($annual, 'annual', $entity->functional_currency);
            $each = $total->dividedBy(12, Currency::decimalsOf($entity->functional_currency), RoundingMode::Down);
            $months = $this->months($entity, $version->year);
            foreach ($months as $i => $m) {
                $this->put($version, $entity, $lineId, $m->format('Y-m'), $i === 11 ? $total->minus($each->multipliedBy(11)) : $each);
            }
            Audit::log('budget_filled', $version, ['entity_id' => $entity->id, 'method' => 'spread', 'pnl_line_id' => $lineId, 'annual' => (string) $total]);
        });
    }

    /** Scale every amount of the entity (or of one line) by ±percent. */
    public function adjust(BudgetVersion $version, Entity $entity, mixed $percent, ?int $lineId = null): void
    {
        DB::transaction(function () use ($version, $entity, $percent, $lineId) {
            $this->assertDraft($version);
            $factor = BigDecimal::one()->plus($this->support->decimal($percent, 'percent')->dividedBy(100, Money::SCALE, RoundingMode::HalfUp));
            $version->amounts()->where('entity_id', $entity->id)->when($lineId, fn ($q, $id) => $q->where('pnl_line_id', $id))->get()
                ->each(fn (BudgetAmount $a) => $a->update(['amount' => Money::str(Money::round(Money::of($a->amount)->multipliedBy($factor), $entity->functional_currency))]));
            Audit::log('budget_filled', $version, ['entity_id' => $entity->id, 'method' => 'adjust', 'percent' => (string) $percent, 'pnl_line_id' => $lineId]);
        });
    }

    /** Fill from the previous fiscal year's actuals, month by month. */
    public function fromActuals(BudgetVersion $version, Entity $entity): void
    {
        DB::transaction(function () use ($version, $entity) {
            $this->assertDraft($version);
            $months = $this->months($entity, $version->year);
            $rows = $this->report->actuals(collect([$entity]), $months[0]->subYearNoOverflow(), $months[11]->subYearNoOverflow()->endOfMonth(), false);
            $types = PnlLine::query()->pluck('type', 'id');

            foreach ($rows->whereNotNull('line_id')->groupBy(fn ($r) => $r->line_id.'|'.$r->month) as $group) {
                $r = $group->first();
                $net = $group->reduce(fn (BigDecimal $c, $x) => $c->plus($x->net), BigDecimal::zero());
                $shown = ($types[$r->line_id] ?? 'expense') === 'expense' ? $net->negated() : $net;
                $month = CarbonImmutable::createFromFormat('Y-m-d', $r->month.'-01')->addYear()->format('Y-m');
                $this->put($version, $entity, (int) $r->line_id, $month, Money::round($shown, $entity->functional_currency));
            }
            Audit::log('budget_filled', $version, ['entity_id' => $entity->id, 'method' => 'from_actuals']);
        });
    }

    /**
     * Payroll and contractor lines from the pay records active each month
     * (converted to the functional currency at today's rate).
     *
     * @return list<string> currencies without a rate (skipped)
     */
    public function fromCompensation(BudgetVersion $version, Entity $entity): array
    {
        return DB::transaction(function () use ($version, $entity) {
            $this->assertDraft($version);
            $lines = PnlLine::query()->whereIn('code', ['payroll', 'contractors'])->pluck('id', 'code');
            $months = $this->months($entity, $version->year);
            $engagements = Engagement::query()->where('entity_id', $entity->id)->overlapping($months[0], $months[11]->endOfMonth())->get();
            $missing = [];

            foreach ($months as $m) {
                $sum = ['payroll' => BigDecimal::zero(), 'contractors' => BigDecimal::zero()];
                foreach ($engagements as $e) {
                    $key = $e->type === EngagementType::Contractor ? 'contractors' : 'payroll';
                    foreach ($this->payroll->forEngagement($e, $m) as $row) {
                        try {
                            $rate = $row['currency'] === $entity->functional_currency ? BigDecimal::one() : $this->rates->rate($row['currency'], $entity->functional_currency, CarbonImmutable::today());
                        } catch (MissingRateException) {
                            $missing[] = $row['currency'];

                            continue;
                        }
                        $sum[$key] = $sum[$key]->plus(Money::convert($row['base'], $rate, $entity->functional_currency));
                    }
                }
                foreach ($sum as $code => $amount) {
                    if (! isset($lines[$code]) && ! $amount->isZero()) {
                        // Other spending shares its line: filling it would wipe that plan.
                        throw new LedgerException(__('The report has no line of its own for pay, so it can\'t be filled in. Type the amounts yourself.'));
                    }
                    if (isset($lines[$code])) {
                        $this->put($version, $entity, (int) $lines[$code], $m->format('Y-m'), $amount->isZero() ? null : $amount);
                    }
                }
            }

            Audit::log('budget_filled', $version, ['entity_id' => $entity->id, 'method' => 'from_compensation']);

            return array_values(array_unique($missing));
        });
    }

    public function transition(BudgetVersion $version, BudgetStatus $to, User $user): void
    {
        DB::transaction(function () use ($version, $to, $user) {
            /** @var BudgetVersion $version */
            $version = BudgetVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            $allowed = match ($to) {
                BudgetStatus::Approved => $version->status === BudgetStatus::Draft,
                BudgetStatus::Draft => $version->status === BudgetStatus::Approved,
                BudgetStatus::Locked => $version->status === BudgetStatus::Approved,
            };
            if (! $allowed) {
                throw new LedgerException(__('This budget is :status.', ['status' => mb_strtolower($version->status->label())]), 'status');
            }

            $version->status = $to;
            $version->approved_by = $to === BudgetStatus::Draft ? null : ($version->approved_by ?? $user->id);
            $version->approved_at = $to === BudgetStatus::Draft ? null : ($version->approved_at ?? now());
            $version->save();
        });
    }

    private function put(BudgetVersion $version, Entity $entity, int $lineId, string $month, ?BigDecimal $amount): void
    {
        $key = ['budget_version_id' => $version->id, 'entity_id' => $entity->id, 'pnl_line_id' => $lineId];
        $existing = BudgetAmount::query()->where($key)->whereDate('month', $month.'-01')->first();

        if ($amount === null || $amount->isZero()) {
            $existing?->delete();

            return;
        }
        if ($existing) {
            $existing->update(['amount' => Money::str($amount)]);

            return;
        }
        BudgetAmount::query()->create([...$key, 'month' => $month.'-01', 'amount' => Money::str($amount)]);
    }

    private function assertDraft(BudgetVersion $version): void
    {
        if ($version->fresh()?->status !== BudgetStatus::Draft) {
            throw new LedgerException(__('Only a draft budget can be changed.'), 'status');
        }
    }
}
