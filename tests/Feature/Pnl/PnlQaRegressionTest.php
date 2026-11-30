<?php

namespace Tests\Feature\Pnl;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\PnlLine;
use App\Pnl\PnlReport;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the reporting/planning QA pass. */
class PnlQaRegressionTest extends LedgerTestCase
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
        $entry = $ledger->createDraft($entity, CarbonImmutable::parse($date), 'QA', JournalType::Manual, [
            new LineInput($this->account($entity, $debit), true, $c, BigDecimal::of($amount), BigDecimal::one()),
            new LineInput($this->account($entity, $credit), false, $c, BigDecimal::of($amount), BigDecimal::one()),
        ], null);
        $ledger->post($entry, null);
    }

    /** @param  array<string, mixed>  $q
     * @return array<string, array<string, mixed>> */
    private function rows(array $q): array
    {
        return collect($this->get(route('pnl.index', $q))->assertOk()->inertiaProps('statement.rows'))->keyBy('code')->all();
    }

    private function line(string $code): PnlLine
    {
        return PnlLine::query()->where('code', $code)->sole();
    }

    public function test_dashboard_counts_unmapped_costs_as_costs_not_revenue(): void
    {
        $e = $this->entity('HOLD');
        $this->actingAs($this->owner());
        $bank = $this->moneyAccount($e)->glAccount->code;
        $this->book($e, $bank, '4100', '5000', '2026-11-10');
        GlAccount::query()->create(['entity_id' => $e->id, 'parent_id' => $this->account($e, '6000')->id, 'code' => '6990', 'name' => 'Odd', 'type' => 'expense', 'is_postable' => true]);
        $this->book($e, '6990', $bank, '50', '2026-11-11');

        $mtd = $this->get(route('dashboard'))->assertOk()->inertiaProps('pnl.mtd');
        $this->assertSame('5000', $mtd['revenue']);
        $this->assertSame('50', $mtd['costs']);
        $this->assertSame('4950', $mtd['net']);
        $this->assertTrue($mtd['unmapped']);
        $this->assertTrue(BigDecimal::of($mtd['revenue'])->minus($mtd['costs'])->isEqualTo($mtd['net']));
    }

    public function test_dashboard_counts_unmapped_income_as_revenue(): void
    {
        $e = $this->entity('HOLD');
        $this->actingAs($this->owner());
        $bank = $this->moneyAccount($e)->glAccount->code;
        $this->book($e, '6100', $bank, '300', '2026-11-10');
        GlAccount::query()->create(['entity_id' => $e->id, 'parent_id' => $this->account($e, '4000')->id, 'code' => '4990', 'name' => 'Odd income', 'type' => 'revenue', 'is_postable' => true]);
        $this->book($e, $bank, '4990', '70', '2026-11-11');

        $mtd = $this->get(route('dashboard'))->assertOk()->inertiaProps('pnl.mtd');
        $this->assertSame('70', $mtd['revenue']);
        $this->assertSame('300', $mtd['costs']);
        $this->assertSame('-230', $mtd['net']);
    }

    public function test_remapping_a_parent_moves_children_that_followed_it(): void
    {
        $e = $this->entity('HOLD');
        $this->actingAs($this->owner());
        $bank = $this->moneyAccount($e)->glAccount->code;
        $parent = $this->account($e, '6400');
        $child = ChartOfAccounts::createChild($parent, 'SaaS');
        $grandchild = ChartOfAccounts::createChild($child, 'Seats');
        $own = ChartOfAccounts::createChild($parent, 'Ads tools');
        $own->update(['pnl_line_id' => $this->line('marketing')->id]); // mapped on purpose
        $this->book($e, $child->code, $bank, '70', '2026-11-05');
        $this->book($e, $grandchild->code, $bank, '5', '2026-11-05');
        $this->book($e, $own->code, $bank, '9', '2026-11-05');

        $office = $this->line('office');
        $this->put(route('pnl.accounts.map', $parent), ['pnl_line_id' => $office->id])->assertSessionHasNoErrors();

        $this->assertSame($office->id, $child->fresh()?->pnl_line_id);
        $this->assertSame($office->id, $grandchild->fresh()?->pnl_line_id);
        $this->assertSame($this->line('marketing')->id, $own->fresh()?->pnl_line_id);
        $r = $this->rows(['entity' => $e->id, 'year' => 2026, 'month' => 11]);
        $this->assertSame('75', $r['office']['actual']);
        $this->assertSame('9', $r['marketing']['actual']);
        $this->assertSame('0', $r['software']['actual']);
    }

    public function test_dashboard_pnl_leaves_out_liquidated_entities_but_cash_keeps_them(): void
    {
        $a = $this->entity('HOLD');
        $b = $this->entity('OLD');
        $this->actingAs($this->owner());
        $this->book($a, $this->moneyAccount($a)->glAccount->code, '4100', '1000', '2026-11-05');
        $this->book($b, $this->moneyAccount($b)->glAccount->code, '4100', '500', '2026-11-05');
        $b->update(['status' => 'liquidated']);

        $r = $this->rows(['entity' => 'all', 'year' => 2026, 'month' => 11]);
        $p = $this->get(route('dashboard'))->assertOk()->inertiaProps();
        $this->assertSame('1000', $r['revenue']['actual']);
        $this->assertSame($r['revenue']['actual'], $p['pnl']['mtd']['revenue']);
        $this->assertSame('1500', $p['cash']['total']); // the money is still there
    }

    public function test_prior_year_of_february_after_a_leap_year_includes_the_29th(): void
    {
        $this->travelTo(CarbonImmutable::parse('2029-03-15 12:00'));
        $e = $this->entity('HOLD');
        $this->actingAs($this->owner());
        $bank = $this->moneyAccount($e)->glAccount->code;
        $this->book($e, '6400', $bank, '100', '2028-02-28');
        $this->book($e, '6400', $bank, '29', '2028-02-29');

        $this->assertSame('129', $this->rows(['entity' => $e->id, 'year' => 2029, 'month' => 2])['software']['prior']);

        [$from, $to] = PnlReport::priorPeriod(CarbonImmutable::parse('2029-02-01'), CarbonImmutable::parse('2029-02-28'));
        $this->assertSame(['2028-02-01', '2028-02-29'], [$from->toDateString(), $to->toDateString()]);
        [, $to] = PnlReport::priorPeriod(CarbonImmutable::parse('2028-02-01'), CarbonImmutable::parse('2028-02-29'));
        $this->assertSame('2027-02-28', $to->toDateString());
        [, $to] = PnlReport::priorPeriod(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-11-15'));
        $this->assertSame('2025-11-15', $to->toDateString()); // mid-month stays mid-month
    }

    public function test_dashboard_ytd_follows_the_fiscal_year_of_a_single_entity(): void
    {
        $ua = $this->entity('UASUB', 'UAH');
        $ua->update(['fiscal_year_start_month' => 4]);
        $this->entity('HOLD'); // not visible to the manager
        $this->rate('UAH', '0.022123893805309735', '2026-03-31');
        $this->rate('UAH', '0.022123893805309735', '2026-05-31');
        $this->rate('UAH', '0.022123893805309735', '2026-11-27');
        $bank = $this->moneyAccount($ua, 'UAH')->glAccount->code;
        $this->book($ua, '6400', $bank, '4520', '2026-03-15'); // FY2025, calendar 2026
        $this->book($ua, '6400', $bank, '9040', '2026-05-15'); // FY2026

        $mgr = $this->userWithRole(SystemRole::Manager, $ua);
        $p = $this->actingAs($mgr)->get(route('dashboard'))->assertOk()->inertiaProps('pnl');
        $this->assertSame('fiscal', $p['ytdBasis']);
        $this->assertSame('2026-04-01', $p['ytd']['from']);
        $this->assertSame('200', $p['ytd']['costs']); // 9040 UAH, not 13560

        // The owner sees several entities: calendar year, labelled so.
        $p = $this->actingAs($this->owner())->get(route('dashboard'))->assertOk()->inertiaProps('pnl');
        $this->assertSame('calendar', $p['ytdBasis']);
        $this->assertSame('2026-01-01', $p['ytd']['from']);

        // Picking the entity in the switcher narrows the dashboard to it.
        $owner = $this->owner();
        $this->actingAs($owner)->put(route('current-entity.update'), ['entity_id' => $ua->id]);
        $p = $this->actingAs($owner)->get(route('dashboard'))->assertOk()->inertiaProps('pnl');
        $this->assertSame('fiscal', $p['ytdBasis']);
        $this->assertSame('200', $p['ytd']['costs']);
    }

    public function test_drill_rows_use_the_line_sign_and_show_the_converted_amount(): void
    {
        $e = $this->entity('HOLD');
        $us = $this->entity('USSUB', 'USD');
        $this->actingAs($this->owner());
        $this->rate('USD', '0.921658986175115207', '2026-10-31'); // 1 EUR = 1.085 USD
        $bank = $this->moneyAccount($e)->glAccount->code;
        $this->book($e, '6600', $bank, '1200', '2026-10-01');
        $this->book($e, '6600', $bank, '800', '2026-10-31');
        $this->book($e, $bank, '6600', '50', '2026-10-15'); // a refund
        $usBank = $this->moneyAccount($us, 'USD')->glAccount->code;
        $this->book($us, '6600', $usBank, '1085', '2026-10-10');
        $this->book($us, $usBank, '4100', '2170', '2026-10-10');

        $fees = $this->line('professional_fees');
        $line = $this->rows(['entity' => $e->id, 'year' => 2026, 'month' => 10])['professional_fees']['actual'];
        $rows = $this->get(route('pnl.drill', ['entity' => $e->id, 'year' => 2026, 'month' => 10, 'line' => $fees->id]))
            ->assertOk()->inertiaProps();
        $this->assertSame('expense', $rows['lineType']);
        $this->assertNull($rows['reportingCurrency']);
        $this->assertSame(['1200', '-50', '800'], array_column($rows['rows'], 'amount'));
        $sum = collect($rows['rows'])->reduce(fn (BigDecimal $c, array $r) => $c->plus($r['amount']), BigDecimal::zero());
        $this->assertTrue($sum->isEqualTo($line));

        // Consolidated: converted at the month's closing rate.
        $c = $this->get(route('pnl.drill', ['entity' => 'all', 'year' => 2026, 'month' => 10, 'line' => $fees->id]))->assertOk()->inertiaProps();
        $this->assertSame('EUR', $c['reportingCurrency']);
        $usd = collect($c['rows'])->firstWhere('currency', 'USD');
        $this->assertSame('1085', $usd['amount']);
        $this->assertSame('1000', $usd['converted']);

        // Revenue keeps income positive.
        $r = $this->get(route('pnl.drill', ['entity' => $us->id, 'year' => 2026, 'month' => 10, 'line' => $this->line('revenue')->id]))->assertOk()->inertiaProps();
        $this->assertSame('revenue', $r['lineType']);
        $this->assertSame('2170', $r['rows'][0]['amount']);
    }
}
