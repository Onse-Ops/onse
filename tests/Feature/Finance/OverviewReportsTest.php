<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\Person;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

class OverviewReportsTest extends LedgerTestCase
{
    private Entity $hold;

    private MoneyAccount $bank;

    private MoneyAccount $wallet;

    private Person $anna;

    private GlAccount $netlify;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rate('USDT', '0.9', '2026-03-01');
        $this->rate('USDT', '0.9', '2026-03-28');
        $this->hold = $this->entity('HOLD');
        $this->bank = $this->moneyAccount($this->hold);
        $this->anna = Person::factory()->create(['legal_name' => 'Anna Koval', 'preferred_name' => null]);
        // Anna's own USDT wallet that paid a company cost: the company owes her.
        $this->wallet = $this->moneyAccount($this->hold, 'USDT', MoneyAccountType::Personal, 'Anna wallet');
        $this->wallet->update(['person_id' => $this->anna->id]);
        $this->netlify = ChartOfAccounts::createChild($this->account($this->hold, '6400'), 'Netlify');

        $bank = $this->bank->glAccount;
        $this->book('2026-01-10', [[$bank, true, '1000'], [$this->account($this->hold, '3150'), false, '1000']]);
        $this->book('2026-02-01', [[$bank, true, '500'], [$this->account($this->hold, '2550'), false, '500']]);
        $this->book('2026-02-15', [[$this->netlify, true, '200'], [$bank, false, '200']]);
        $this->book('2026-03-05', [[$bank, true, '300'], [$this->account($this->hold, '4100'), false, '300']]);
        $this->book('2026-03-20', [[$this->account($this->hold, '6100'), true, '120'], [$this->account($this->hold, '2200'), false, '120', $this->anna->id]]);
        // 100 USDT at 0.9 = 90 EUR of travel paid from Anna's wallet.
        $ledger = app(Ledger::class);
        $entry = $ledger->createDraft($this->hold, CarbonImmutable::parse('2026-03-01'), 'Flight', JournalType::Manual, [
            new LineInput($this->account($this->hold, '6700'), true, 'EUR', BigDecimal::of('90'), BigDecimal::one()),
            new LineInput($this->wallet->glAccount, false, 'USDT', BigDecimal::of('100'), BigDecimal::of('0.9')),
        ], null);
        $ledger->post($entry, null);

        $this->actingAs($this->owner());
    }

    /** @param list<array{0: GlAccount, 1: bool, 2: string, 3?: int}> $lines */
    private function book(string $date, array $lines): void
    {
        $ledger = app(Ledger::class);
        $entry = $ledger->createDraft($this->hold, CarbonImmutable::parse($date), 'Test', JournalType::Manual, array_map(
            fn ($l) => new LineInput($l[0], $l[1], 'EUR', BigDecimal::of($l[2]), BigDecimal::one(), personId: $l[3] ?? null),
            $lines,
        ), null);
        $ledger->post($entry, null);
    }

    public function test_categories_show_the_chart_as_a_tree_with_months(): void
    {
        $report = $this->get(route('finance.reports.categories', ['entity' => $this->hold->id, 'from' => '2026-01-01', 'to' => '2026-03-31']))
            ->assertOk()->inertiaProps('report');

        $rows = collect($report['rows'])->keyBy('code');
        $this->assertSame(['2026-01', '2026-02', '2026-03'], array_column($report['columns'], 'key'));
        // Income first, then costs, then the balance sheet; money accounts are not categories.
        $this->assertSame('4000', $report['rows'][0]['code']);
        $this->assertFalse($rows->has($this->bank->glAccount->code));

        $this->assertSame('410', $rows['6000']['total']);
        $this->assertTrue($rows['6000']['hasChildren']);
        $this->assertSame('200', $rows['6400']['total']);
        $this->assertSame($rows['6400']['key'], $rows[$this->netlify->code]['parent']);
        $this->assertSame(2, $rows[$this->netlify->code]['depth']);
        $this->assertSame('200', $rows[$this->netlify->code]['columns']['2026-02']);
        $this->assertSame('0', $rows[$this->netlify->code]['columns']['2026-03']);
        $this->assertSame('300', $rows['4000']['total']);
        $this->assertSame('1000', $rows['3150']['total']);

        $csv = $this->get(route('finance.reports.categories', ['entity' => $this->hold->id, 'from' => '2026-01-01', 'to' => '2026-03-31', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Netlify', $csv);
    }

    public function test_funding_shows_sources_spending_cash_and_burn(): void
    {
        $report = $this->get(route('finance.reports.funding', ['entity' => $this->hold->id, 'to' => '2026-03-31']))
            ->assertOk()->inertiaProps('report');

        $this->assertSame('1000', $report['groups']['owners']['total']);
        $this->assertSame('500', $report['groups']['loans']['total']);
        $this->assertSame('90', $report['groups']['people']['total']);
        $this->assertSame('Anna Koval', $report['groups']['people']['items'][0]['name']);
        $this->assertSame('1590', $report['funding']);
        $this->assertSame('300', $report['income']);
        $this->assertSame('410', $report['spent']);
        // 1000 + 500 − 200 + 300 on the bank.
        $this->assertSame('1600', $report['cash']['end']);
        $this->assertSame('0', $report['cash']['start']);
        // Jan–Mar costs over three months.
        $this->assertSame('136.67', $report['burn']);
        $this->assertSame('11.7', $report['runway']);
        $this->assertCount(3, $report['monthly']);

        $this->get(route('finance.reports.funding', ['entity' => $this->hold->id, 'format' => 'csv']))->assertOk();
    }

    public function test_debts_list_who_is_owed_what(): void
    {
        $report = $this->get(route('finance.reports.debts', ['entity' => $this->hold->id, 'as_of' => '2026-03-31']))
            ->assertOk()->inertiaProps('report');

        $owe = collect($report['sections']['owe'])->keyBy('code');
        // Anna's wallet: held in USDT, valued at the day's rate.
        $wallet = $owe['2150']['items'][0];
        $this->assertSame('Anna Koval', $wallet['who']);
        $this->assertSame('USDT', $wallet['currency']);
        $this->assertSame('100', $wallet['native']);
        $this->assertSame('90', $wallet['value']);
        $this->assertSame('Anna Koval', $owe['2200']['items'][0]['who']);
        $this->assertSame('120', $owe['2200']['total']);
        $this->assertSame('500', $owe['2550']['total']);
        $this->assertSame('710', $report['owe']);
        $this->assertSame('0', $report['owed']);

        // Before the salary was booked it was not owed.
        $before = $this->get(route('finance.reports.debts', ['entity' => $this->hold->id, 'as_of' => '2026-03-06']))->inertiaProps('report');
        $this->assertSame('590', $before['owe']);

        $this->get(route('finance.reports.debts', ['entity' => $this->hold->id, 'format' => 'csv']))->assertOk();
    }

    public function test_consolidated_views_need_the_permission_and_skip_intercompany(): void
    {
        $this->get(route('finance.reports.debts', ['entity' => 'all', 'as_of' => '2026-03-31']))->assertOk()->assertInertia(fn ($p) => $p->where('filters.entity', 'all'));

        // Without reports.consolidated: falls back to an entity the user can see.
        $manager = $this->userWithRole(SystemRole::Manager, $this->hold);
        $this->actingAs($manager)->get(route('finance.reports.categories', ['entity' => 'all']))->assertOk()->assertInertia(fn ($p) => $p->where('filters.entity', $this->hold->id));
    }

    public function test_the_holding_view_merges_entities_in_the_reporting_currency(): void
    {
        $this->rate('USD', '0.5', '2026-02-10');
        $beta = $this->entity('BETA', 'USD');
        $card = $this->moneyAccount($beta, 'USD', name: 'Card');
        $ledger = app(Ledger::class);
        $entry = $ledger->createDraft($beta, CarbonImmutable::parse('2026-02-10'), 'Hosting', JournalType::Manual, [
            new LineInput($this->account($beta, '6400'), true, 'USD', BigDecimal::of('100'), BigDecimal::one()),
            new LineInput($card->glAccount, false, 'USD', BigDecimal::of('100'), BigDecimal::one()),
        ], null);
        $ledger->post($entry, null);

        $report = $this->get(route('finance.reports.categories', ['entity' => 'all', 'from' => '2026-01-01', 'to' => '2026-03-31']))
            ->assertOk()->inertiaProps('report');
        $rows = collect($report['rows'])->keyBy('code');

        // 200 EUR at HOLD + 100 USD at 0.5 in one row, with a link per entity that posted to it directly.
        $this->assertSame('250', $rows['6400']['total']);
        $this->assertSame(['BETA'], array_column($rows['6400']['links'], 'entity'));
        $this->assertCount(1, $rows[$this->netlify->code]['links']);
    }

    public function test_the_pnl_shows_financing_next_to_the_result(): void
    {
        $f = $this->get(route('pnl.index', ['entity' => $this->hold->id, 'year' => 2026, 'month' => 3, 'mode' => 'ytd']))->assertOk()->inertiaProps('financing');

        $groups = collect($f['groups'])->keyBy('key');
        $this->assertSame(['owners', 'loans', 'people'], $groups->keys()->all());
        $this->assertSame('1000', $groups['owners']['actual']);
        $this->assertSame('3150', $groups['owners']['items'][0]['code']);
        $this->assertSame('500', $groups['loans']['actual']);
        $this->assertSame('Anna Koval', $groups['people']['items'][0]['name']);
        $this->assertSame('90', $groups['people']['actual']);
        $this->assertSame('1590', $f['actual']);
        $this->assertSame('0', $f['prior']);

        // Only March: the loan and the owners' money came earlier.
        $march = $this->get(route('pnl.index', ['entity' => $this->hold->id, 'year' => 2026, 'month' => 3]))->assertOk()->inertiaProps('financing');
        $this->assertSame(['people'], array_column($march['groups'], 'key'));

        $csv = $this->get(route('pnl.export', ['entity' => $this->hold->id, 'year' => 2026, 'month' => 3, 'mode' => 'ytd', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Financing (not in the P&L)', $csv);
        $this->assertStringContainsString('Total financing', $csv);
        $this->get(route('pnl.export', ['entity' => $this->hold->id, 'year' => 2026, 'month' => 3, 'mode' => 'ytd', 'format' => 'pdf']))->assertOk();
    }
}
