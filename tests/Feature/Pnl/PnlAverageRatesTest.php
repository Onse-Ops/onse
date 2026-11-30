<?php

namespace Tests\Feature\Pnl;

use App\Enums\JournalType;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\PnlLine;
use App\Pnl\PnlReport;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Tests\Feature\Finance\LedgerTestCase;

/** Consolidated P&L converts at monthly average rates (PRD §5.5). */
class PnlAverageRatesTest extends LedgerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 12:00'));
    }

    private function book(Entity $entity, string $debit, string $credit, string $amount, string $date): void
    {
        $ledger = app(Ledger::class);
        $c = $entity->functional_currency;
        $entry = $ledger->createDraft($entity, CarbonImmutable::parse($date), 'FX', JournalType::Manual, [
            new LineInput($this->account($entity, $debit), true, $c, BigDecimal::of($amount), BigDecimal::one()),
            new LineInput($this->account($entity, $credit), false, $c, BigDecimal::of($amount), BigDecimal::one()),
        ], null);
        $ledger->post($entry, null);
    }

    /** October 2026: 1–20 alternating 0.80/0.90, then 1.00 on the 30th (21 rate days). */
    private function octoberRates(): void
    {
        for ($d = 1; $d <= 20; $d++) {
            $this->rate('USD', $d % 2 === 1 ? '0.8' : '0.9', sprintf('2026-10-%02d', $d));
        }
        $this->rate('USD', '1', '2026-10-30');
    }

    /** @return array<string, array<string, mixed>> */
    private function statement(Entity ...$entities): array
    {
        $s = app(PnlReport::class)->statement(collect($entities), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'), 'EUR', true, null);

        return collect($s['rows'])->keyBy('code')->all();
    }

    public function test_finished_month_uses_the_average_of_its_daily_rates(): void
    {
        $this->octoberRates();
        $avg = app(ExchangeRates::class)->monthlyAverage('USD', 'EUR', CarbonImmutable::parse('2026-10-01'));

        $this->assertSame('average', $avg['basis']);
        $this->assertSame(21, $avg['days']);
        // (10 × 0.8 + 10 × 0.9 + 1) / 21
        $this->assertTrue($avg['rate']->toScale(9, RoundingMode::HalfUp)->isEqualTo('0.857142857'));
    }

    public function test_consolidated_pnl_converts_at_the_monthly_average_not_the_closing_rate(): void
    {
        $this->octoberRates();
        $eu = $this->entity('HOLD');
        $us = $this->entity('US', 'USD');
        $this->book($us, $this->moneyAccount($us, 'USD')->glAccount->code, '4100', '1000', '2026-10-31');
        $this->book($eu, $this->moneyAccount($eu)->glAccount->code, '4100', '100', '2026-10-15');

        $rows = $this->statement($eu, $us);

        $this->assertSame('957.14', $rows['revenue']['actual']); // 100 + 1000 × 0.857142… (closing would give 1100)
        $s = app(PnlReport::class)->statement(collect([$eu, $us]), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'), 'EUR', true, null);
        $this->assertSame([['from' => 'USD', 'to' => 'EUR', 'month' => '2026-10', 'rate' => '0.857143', 'basis' => 'average', 'days' => 21]], $s['rates']);
    }

    public function test_budget_converts_at_the_same_average_as_the_actuals(): void
    {
        $this->octoberRates();
        $us = $this->entity('US', 'USD');
        $this->actingAs($this->owner());
        $this->book($us, $this->moneyAccount($us, 'USD')->glAccount->code, '4100', '1000', '2026-10-10');
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => '2026'])->assertSessionHasNoErrors();
        $version = BudgetVersion::query()->sole();
        $revenue = PnlLine::query()->where('code', 'revenue')->sole();
        $this->put(route('budgets.save', $version), ['entity_id' => $us->id, 'cells' => [$revenue->id => ['2026-10' => '1000']]])->assertSessionHasNoErrors();

        $s = app(PnlReport::class)->statement(collect([$us]), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'), 'EUR', true, $version);
        $row = collect($s['rows'])->firstWhere('code', 'revenue');

        $this->assertSame('857.14', $row['actual']);
        $this->assertSame('857.14', $row['budget']);
        $this->assertSame('0', $row['variance']); // no FX noise in the variance
    }

    public function test_sparse_finished_month_falls_back_to_the_closing_rate(): void
    {
        $this->rate('USD', '0.8', '2026-09-05');
        $this->rate('USD', '0.9', '2026-09-20');
        $this->rate('USD', '0.95', '2026-09-28');

        $r = app(ExchangeRates::class)->monthlyAverage('USD', 'EUR', CarbonImmutable::parse('2026-09-01'));

        $this->assertSame('closing', $r['basis']);
        $this->assertSame(3, $r['days']);
        $this->assertTrue($r['rate']->isEqualTo('0.95'));
    }

    public function test_month_in_progress_averages_the_days_so_far(): void
    {
        $this->rate('USD', '0.8', '2026-11-02');
        $this->rate('USD', '0.9', '2026-11-03');
        $this->rate('USD', '1', '2026-11-25');

        $r = app(ExchangeRates::class)->monthlyAverage('USD', 'EUR', CarbonImmutable::parse('2026-11-01'));

        $this->assertSame('average', $r['basis']);
        $this->assertSame(3, $r['days']);
        $this->assertTrue($r['rate']->isEqualTo('0.9'));
    }

    public function test_cross_rate_carries_the_other_currency_forward(): void
    {
        $this->rate('USD', '0.9', '2026-10-28'); // carried into November
        $this->rate('UAH', '0.02', '2026-11-02');
        $this->rate('UAH', '0.025', '2026-11-03');

        $r = app(ExchangeRates::class)->monthlyAverage('USD', 'UAH', CarbonImmutable::parse('2026-11-01'));

        $this->assertSame(2, $r['days']); // 45 and 36
        $this->assertTrue($r['rate']->isEqualTo('40.5'));
    }

    public function test_drill_and_matrix_show_the_rates_used(): void
    {
        $this->octoberRates();
        $eu = $this->entity('HOLD');
        $us = $this->entity('US', 'USD');
        $this->actingAs($this->owner());
        $this->book($us, $this->moneyAccount($us, 'USD')->glAccount->code, '4100', '1000', '2026-10-31');
        $this->book($eu, $this->moneyAccount($eu)->glAccount->code, '4100', '1', '2026-10-31');
        $line = PnlLine::query()->where('code', 'revenue')->sole();

        $drill = $this->get(route('pnl.drill', ['entity' => 'all', 'year' => 2026, 'month' => 10, 'line' => $line->id]))->assertOk()->inertiaProps();
        $this->assertSame('857.14', collect($drill['rows'])->firstWhere('entity', 'US')['converted']);
        $this->assertSame('average', $drill['rates'][0]['basis']);

        $matrix = $this->get(route('pnl.matrix', ['year' => 2026, 'month' => 10]))->assertOk()->inertiaProps('matrix');
        $this->assertSame('0.857143', $matrix['rates'][0]['rate']);
    }

    public function test_sparse_month_without_a_closing_rate_uses_the_days_it_has(): void
    {
        $this->rate('USD', '0.8', '2026-09-02');
        $this->rate('USD', '0.9', '2026-09-10'); // nothing in the last week of September

        $r = app(ExchangeRates::class)->monthlyAverage('USD', 'EUR', CarbonImmutable::parse('2026-09-01'));

        $this->assertSame('average', $r['basis']);
        $this->assertSame(2, $r['days']);
        $this->assertTrue($r['rate']->isEqualTo('0.85'));
    }

    public function test_month_without_any_rate_is_still_reported_missing(): void
    {
        $us = $this->entity('US', 'USD');
        $this->book($us, $this->moneyAccount($us, 'USD')->glAccount->code, '4100', '1000', '2026-10-10');

        $s = app(PnlReport::class)->statement(collect([$us]), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'), 'EUR', true, null);

        $this->assertSame(['USD/EUR 2026-10'], $s['missingRates']);
    }
}
