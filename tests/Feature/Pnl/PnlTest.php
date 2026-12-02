<?php

namespace Tests\Feature\Pnl;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\BudgetVersion;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Person;
use App\Models\PnlLine;
use App\Notifications\BudgetOverrun;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Finance\LedgerTestCase;

class PnlTest extends LedgerTestCase
{
    private Entity $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->entity('ALPHA');
        $this->actingAs($this->owner());
    }

    /** Post Dr $debit / Cr $credit for $amount (functional currency). */
    private function book(Entity $entity, string $debit, string $credit, string $amount, string $date = '2026-11-10'): void
    {
        $ledger = app(Ledger::class);
        $one = BigDecimal::one();
        $c = $entity->functional_currency;
        $entry = $ledger->createDraft($entity, CarbonImmutable::parse($date), 'Test', JournalType::Manual, [
            new LineInput($this->account($entity, $debit), true, $c, BigDecimal::of($amount), $one),
            new LineInput($this->account($entity, $credit), false, $c, BigDecimal::of($amount), $one),
        ], null);
        $ledger->post($entry, null);
    }

    private function line(string $code): PnlLine
    {
        return PnlLine::query()->where('code', $code)->sole();
    }

    /** @return array<string, array<string, mixed>> rows by code */
    private function statement(array $query): array
    {
        $rows = [];
        $this->get(route('pnl.index', $query))->assertOk()->assertInertia(function ($p) use (&$rows) {
            $rows = collect($p->toArray()['props']['statement']['rows'])->keyBy('code')->all();
        });

        return $rows;
    }

    private function money(Entity $e): string
    {
        return $this->moneyAccount($e, $e->functional_currency, name: 'Bank '.uniqid())->glAccount->code;
    }

    public function test_statement_follows_the_structure_with_subtotals(): void
    {
        $bank = $this->money($this->a);
        $this->book($this->a, $bank, '4100', '1000');
        $this->book($this->a, '6300', $bank, '300');
        $this->book($this->a, '5100', $bank, '100');
        $this->book($this->a, '6300', $bank, '999', '2026-10-10'); // other month

        $rows = $this->statement(['entity' => $this->a->id, 'year' => 2026, 'month' => 11]);

        $this->assertSame('1000', $rows['revenue']['actual']);
        $this->assertSame('100', $rows['cogs']['actual']);
        $this->assertSame('900', $rows['gross_profit']['actual']);
        $this->assertSame('300', $rows['marketing']['actual']);
        $this->assertSame('600', $rows['net_profit']['actual']);

        $ytd = $this->statement(['entity' => $this->a->id, 'year' => 2026, 'month' => 11, 'mode' => 'ytd']);
        $this->assertSame('1299', $ytd['marketing']['actual']);
    }

    public function test_unmapped_accounts_are_flagged_but_counted(): void
    {
        $bank = $this->money($this->a);
        $odd = GlAccount::query()->create(['entity_id' => $this->a->id, 'parent_id' => $this->account($this->a, '6000')->id, 'code' => '6990', 'name' => 'Odd', 'type' => 'expense', 'is_postable' => true]);
        $this->book($this->a, '6990', $bank, '50');

        $this->get(route('pnl.index', ['entity' => $this->a->id, 'year' => 2026, 'month' => 11]))
            ->assertInertia(fn ($p) => $p->where('statement.unmappedAccounts', 1));
        $rows = $this->statement(['entity' => $this->a->id, 'year' => 2026, 'month' => 11]);
        $this->assertSame('-50', $rows['unmapped']['actual']);
        $this->assertSame('-50', $rows['net_profit']['actual']);

        // Map it; children of mapped accounts follow their parent.
        $this->put(route('pnl.accounts.map', $odd), ['pnl_line_id' => $this->line('office')->id])->assertSessionHasNoErrors();
        $this->assertSame('50', $this->statement(['entity' => $this->a->id, 'year' => 2026, 'month' => 11])['office']['actual']);
        $child = ChartOfAccounts::createChild($this->account($this->a, '6400'), 'SaaS');
        $this->assertSame($this->line('software')->id, $child->pnl_line_id);
    }

    public function test_consolidation_eliminates_intercompany_and_converts(): void
    {
        $b = $this->entity('BETA', 'USD');
        $this->rate('USD', '0.9', '2026-11-27');
        $this->book($this->a, $this->money($this->a), '4800', '500');   // IC revenue in A (EUR)
        $this->book($b, '6850', $this->money($b), '500');               // IC cost in B (USD)
        $this->book($b, $this->money($b), '4100', '1000');              // external revenue in B

        $rows = $this->statement(['entity' => 'all', 'year' => 2026, 'month' => 11]);
        $this->assertSame('900', $rows['revenue']['actual']); // 1000 USD × 0.9, IC gone
        $this->assertSame('0', $rows['other_opex']['actual']);

        $this->get(route('pnl.matrix', ['year' => 2026, 'month' => 11]))->assertInertia(function ($p) {
            $m = $p->toArray()['props']['matrix'];
            $revenue = collect($m['rows'])->firstWhere('code', 'revenue')['values'];
            $this->assertSame(['500', '900', '-500', '900'], $revenue); // ALPHA, BETA, eliminations, total
        });

        // Without reports.consolidated the holding view is refused.
        $this->actingAs($this->userWithRole(SystemRole::Manager, $this->a))->get(route('pnl.matrix'))->assertForbidden();
    }

    public function test_budget_grid_helpers_and_variance(): void
    {
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => '2026 Budget v1'])->assertSessionHasNoErrors();
        $version = BudgetVersion::query()->sole();
        $marketing = $this->line('marketing');

        $this->put(route('budgets.save', $version), ['entity_id' => $this->a->id, 'cells' => [$marketing->id => ['2026-11' => '250']]])->assertSessionHasNoErrors();
        $this->put(route('budgets.save', $version), ['entity_id' => $this->a->id, 'cells' => [$this->line('ebitda')->id => ['2026-11' => '1']]])->assertSessionHasErrors('cells');
        $this->post(route('budgets.apply', $version), ['entity_id' => $this->a->id, 'action' => 'spread', 'pnl_line_id' => $this->line('revenue')->id, 'annual' => '1000'])->assertSessionHasNoErrors();
        $this->post(route('budgets.apply', $version), ['entity_id' => $this->a->id, 'action' => 'adjust', 'pnl_line_id' => $marketing->id, 'percent' => '20'])->assertSessionHasNoErrors();

        $this->assertSame('300', (string) BigDecimal::of($version->amounts()->where('pnl_line_id', $marketing->id)->sole()->amount)->strippedOfTrailingZeros());
        $revenue = $version->amounts()->where('pnl_line_id', $this->line('revenue')->id)->orderBy('month')->pluck('amount')->map(fn ($v) => (string) BigDecimal::of($v)->strippedOfTrailingZeros());
        $this->assertSame('83.33', $revenue[0]);
        $this->assertSame('83.37', $revenue[11]); // remainder in the last month

        $this->book($this->a, '6300', $this->money($this->a), '330');
        $rows = $this->statement(['entity' => $this->a->id, 'year' => 2026, 'month' => 11, 'version' => $version->id]);
        $this->assertSame('300', $rows['marketing']['budget']);
        $this->assertSame('30', $rows['marketing']['variance']);
        $this->assertFalse($rows['marketing']['favorable']);
        $this->assertSame('10', $rows['marketing']['variancePct']);

        // Approved budgets are read-only.
        $this->post(route('budgets.status', $version), ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->put(route('budgets.save', $version), ['entity_id' => $this->a->id, 'cells' => [$marketing->id => ['2026-11' => '1']]])->assertSessionHasErrors('status');
    }

    public function test_payroll_budget_from_current_pay_and_entity_scope(): void
    {
        $person = Person::factory()->create();
        $e = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $this->a->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-07-01']);
        $e->compensations()->create(['amount' => '3000', 'currency_code' => 'EUR', 'effective_from' => '2026-07-01']);
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => 'B']);
        $version = BudgetVersion::query()->sole();

        $this->post(route('budgets.apply', $version), ['entity_id' => $this->a->id, 'action' => 'from_compensation'])->assertSessionHasNoErrors();
        $this->assertSame(6, $version->amounts()->where('pnl_line_id', $this->line('payroll')->id)->count()); // Jul–Dec

        // A manager of another entity cannot edit A's budget.
        $other = $this->userWithRole(SystemRole::Manager, $this->entity('OTHER'));
        $this->actingAs($other)->put(route('budgets.save', $version), ['entity_id' => $this->a->id, 'cells' => [$this->line('office')->id => ['2026-11' => '1']]])->assertForbidden();
        $this->actingAs($other)->post(route('budgets.status', $version), ['status' => 'approved'])->assertForbidden();
    }

    public function test_over_budget_alert_is_sent_once(): void
    {
        Notification::fake();
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => 'B']);
        $version = BudgetVersion::query()->sole();
        $this->put(route('budgets.save', $version), ['entity_id' => $this->a->id, 'cells' => [$this->line('marketing')->id => ['2026-11' => '100']]]);
        $this->post(route('budgets.status', $version), ['status' => 'approved']);
        $this->book($this->a, '6300', $this->money($this->a), '105');

        $this->artisan('pnl:alerts')->assertSuccessful();
        Notification::assertNothingSent(); // 5% < 10% threshold

        $this->book($this->a, '6300', $this->money($this->a), '20');
        $this->artisan('pnl:alerts')->assertSuccessful();
        $this->artisan('pnl:alerts')->assertSuccessful();
        Notification::assertSentTimes(BudgetOverrun::class, 1);
    }

    public function test_drill_leaves_out_mistakes_reversed_in_the_same_month(): void
    {
        $this->book($this->a, '6300', $this->money($this->a), '42');
        $this->book($this->a, '6300', $this->money($this->a), '7');
        $wrong = JournalEntry::query()->latest('id')->firstOrFail();
        app(Ledger::class)->reverse($wrong, CarbonImmutable::parse('2026-11-20'), null);

        $this->get(route('pnl.drill', ['entity' => $this->a->id, 'year' => 2026, 'month' => 11, 'line' => $this->line('marketing')->id]))
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('rows.0.amount', '42'));
    }

    public function test_drill_export_and_dashboard(): void
    {
        // The dashboard shows month to date: stay in the booked month.
        $this->travelTo(CarbonImmutable::parse('2026-11-27 12:00'));
        $this->book($this->a, '6300', $this->money($this->a), '42');

        $this->get(route('pnl.drill', ['entity' => $this->a->id, 'year' => 2026, 'month' => 11, 'line' => $this->line('marketing')->id]))
            ->assertInertia(fn ($p) => $p->has('rows', 1)->where('rows.0.amount', '42'));

        $response = $this->get(route('pnl.export', ['entity' => $this->a->id, 'year' => 2026, 'month' => 11]));
        $response->assertOk();
        $this->assertStringStartsWith('PK', $response->streamedContent()); // a zip (xlsx)

        $this->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('pnl.mtd.costs', '42')->has('tasks.payrollDue')->has('cash.byEntity'));
    }

    public function test_structure_is_edited_by_settings_managers_only(): void
    {
        $this->post(route('pnl.structure.store'), ['name' => 'Research', 'kind' => 'line', 'type' => 'expense'])->assertSessionHasNoErrors();
        $research = PnlLine::query()->where('name', 'Research')->sole();
        $this->post(route('pnl.structure.move', $research), ['direction' => 'up'])->assertSessionHasNoErrors();
        $this->assertLessThan($this->line('net_profit')->position, $research->fresh()->position);
        $this->delete(route('pnl.structure.destroy', $this->line('marketing')))->assertSessionHasErrors('line'); // accounts use it

        $this->actingAs($this->userWithRole(SystemRole::Finance))->post(route('pnl.structure.store'), ['name' => 'X', 'kind' => 'line', 'type' => 'expense'])->assertForbidden();
    }
}
