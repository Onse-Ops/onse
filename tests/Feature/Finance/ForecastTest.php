<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\RecurringTemplate;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

class ForecastTest extends LedgerTestCase
{
    private Entity $hold;

    private MoneyAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00'));
        $this->rate('USD', '0.5', '2026-03-05');
        $this->hold = $this->entity('HOLD');
        $this->bank = $this->moneyAccount($this->hold);
        $usd = $this->moneyAccount($this->hold, 'USD', name: 'USD bank');

        // 1000 EUR in the bank today.
        $ledger = app(Ledger::class);
        $entry = $ledger->createDraft($this->hold, CarbonImmutable::parse('2026-01-10'), 'Capital', JournalType::Manual, [
            new LineInput($this->bank->glAccount, true, 'EUR', BigDecimal::of('1000'), BigDecimal::one()),
            new LineInput($this->account($this->hold, '3150'), false, 'EUR', BigDecimal::of('1000'), BigDecimal::one()),
        ], null);
        $ledger->post($entry, null);

        $template = fn (array $over) => RecurringTemplate::query()->create([
            'entity_id' => $this->hold->id, 'type' => 'expense', 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->hold, '6400')->id, 'every_months' => 1, 'is_active' => true, ...$over,
        ]);
        $template(['description' => 'Office rent', 'amount' => '200', 'next_date' => '2026-03-15', 'end_date' => '2026-05-31']);
        $template(['description' => 'Hosting', 'amount' => '300', 'money_account_id' => $usd->id, 'every_months' => 3, 'next_date' => '2026-04-01']);
        $template(['description' => 'Retainer', 'type' => 'income', 'amount' => '500', 'category_id' => $this->account($this->hold, '4100')->id, 'next_date' => '2026-03-20']);
        $template(['description' => 'Paused', 'amount' => '999', 'next_date' => '2026-03-20', 'is_active' => false]);

        // 1000 EUR a month until mid-April; an hourly contractor nobody can predict.
        $anna = Person::factory()->create(['legal_name' => 'Anna Koval', 'preferred_name' => null]);
        Engagement::query()->create(['person_id' => $anna->id, 'entity_id' => $this->hold->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01', 'end_date' => '2026-04-15'])
            ->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $hank = Person::factory()->create(['legal_name' => 'Hank Hourly', 'preferred_name' => null]);
        Engagement::query()->create(['person_id' => $hank->id, 'entity_id' => $this->hold->id, 'type' => 'contractor', 'title' => 'Designer', 'start_date' => '2026-01-01'])
            ->compensations()->create(['amount' => '45', 'currency_code' => 'EUR', 'period' => 'hourly', 'effective_from' => '2026-01-01']);

        $this->actingAs($this->owner());
    }

    public function test_it_projects_recurring_payments_payroll_and_cash(): void
    {
        $r = $this->get(route('finance.forecast', ['entity' => $this->hold->id, 'months' => 6]))->assertOk()->inertiaProps('report');

        $this->assertSame(['2026-03', '2026-04', '2026-05', '2026-06', '2026-07', '2026-08'], $r['months']);
        $sections = collect($r['sections'])->keyBy('key');
        $recurring = collect($sections['recurring']['items'])->keyBy('label');
        $this->assertSame(['Hosting', 'Office rent'], $recurring->keys()->all(), 'paused templates are left out');
        // Rent until its end date; hosting quarterly from its anchor, 300 USD at 0.5.
        $this->assertSame(['200', '200', '200', '0', '0', '0'], array_values($recurring['Office rent']['columns']));
        $this->assertSame(['0', '150', '0', '0', '150', '0'], array_values($recurring['Hosting']['columns']));
        $this->assertSame('300', $recurring['Hosting']['amount']);

        // Payroll prorated to the end of the engagement: 15/30 of April.
        $pay = $sections['payroll']['items'];
        $this->assertCount(1, $pay);
        $this->assertSame('Anna Koval', $pay[0]['label']);
        $this->assertSame(['1000', '500', '0', '0', '0', '0'], array_values($pay[0]['columns']));
        $this->assertSame([['name' => 'Hank Hourly', 'title' => 'Designer', 'entity' => 'HOLD']], $r['manual']);

        $this->assertSame('3000', $r['totals']['income']);
        $this->assertSame('2400', $r['totals']['expenses']);
        $this->assertSame('400', $r['totals']['monthlyExpenses']);
        $this->assertSame('1000', $r['cashStart']);
        // 1000 + 500 − 1200 = 300; 300 + 500 − 850 = −50: runs out in April.
        $this->assertSame('300', $r['cash']['2026-03']);
        $this->assertSame('-50', $r['cash']['2026-04']);
        $this->assertSame('2026-04', $r['runsOut']);
        $this->assertSame('1600', $r['cash']['2026-08']);
    }

    public function test_a_paid_payroll_month_is_not_counted_again(): void
    {
        PayrollRun::query()->create(['entity_id' => $this->hold->id, 'period' => '2026-03-01'])->forceFill(['status' => 'paid'])->save();

        $r = $this->get(route('finance.forecast', ['entity' => $this->hold->id, 'months' => 3]))->assertOk()->inertiaProps('report');
        $pay = collect($r['sections'])->firstWhere('key', 'payroll')['items'];
        $this->assertSame(['0', '500', '0'], array_values($pay[0]['columns']));
    }

    public function test_payroll_is_left_out_without_compensation_view(): void
    {
        $manager = $this->userWithRole(SystemRole::Manager, $this->hold);

        $r = $this->actingAs($manager)->get(route('finance.forecast', ['entity' => $this->hold->id]))->assertOk()->inertiaProps('report');
        $this->assertSame([], collect($r['sections'])->firstWhere('key', 'payroll')['items']);
        $this->assertSame([], $r['manual']);
        $this->assertSame(['HOLD'], $r['payrollHidden']);
        $this->assertCount(12, $r['months']);
    }

    public function test_it_downloads_as_csv(): void
    {
        $csv = $this->get(route('finance.forecast', ['entity' => $this->hold->id, 'months' => 3, 'format' => 'csv']))->assertOk()->streamedContent();

        $this->assertStringContainsString('Office rent', $csv);
        $this->assertStringContainsString('Anna Koval', $csv);
        $this->assertStringContainsString('2026-05', $csv);
    }
}
