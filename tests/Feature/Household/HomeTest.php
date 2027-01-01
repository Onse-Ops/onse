<?php

namespace Tests\Feature\Household;

use App\Banking\BankInbox;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Ledger\MoneyAccounts;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\PnlLine;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;

/** The family's home screen: the figures, and who sees them. */
class HomeTest extends HouseholdTestCase
{
    private Entity $ours;

    private MoneyAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 09:00');
        $this->actingAs($this->theOwner());
        $this->ours = $this->books();
        $this->bank = $this->account($this->ours, '1000', '2026-04-01');
    }

    private function account(Entity $books, string $balance, string $date, string $name = 'Bank'): MoneyAccount
    {
        return app(MoneyAccounts::class)->open($books, MoneyAccountType::Bank, ['name' => $name, 'currency_code' => 'EUR', 'opening_balance' => $balance, 'opening_date' => $date], $this->theOwner())['account'];
    }

    private function record(string $type, string $code, string $amount, string $date): void
    {
        $this->post(route('finance.transactions.store', $type), ['entity_id' => $this->ours->id, 'date' => $date, 'money_account_id' => $this->bank->id, 'category_id' => $this->category($code),
            'amount' => $amount, 'description' => 'x', 'post' => true])->assertSessionHasNoErrors();
    }

    private function category(string $code): int
    {
        return (int) GlAccount::query()->where('entity_id', $this->ours->id)->where('code', $code)->value('id');
    }

    /** @return array<string, mixed> */
    private function widgets(?User $as = null): array
    {
        $this->app->forgetScopedInstances();

        return $this->actingAs($as ?? $this->theOwner())->get(route('dashboard'))->assertOk()->inertiaProps('widgets');
    }

    public function test_what_we_have_and_how_it_changed(): void
    {
        $this->record('income', '4010', '500', '2026-05-10');
        $this->record('expense', '5110', '100', '2026-06-05');
        // Added this month with what was already in it: not money gained.
        $this->account($this->ours, '5000', '2026-06-10', 'Savings');

        $have = $this->widgets()['have'];
        $this->assertSame(['6400', '-100'], [$have['total'], $have['change']]);
        $this->assertSame(['Savings', 'Bank'], array_column($have['accounts'], 'name'));
    }

    public function test_the_change_is_left_out_when_everything_started_this_month(): void
    {
        $books = $this->books('NEW');
        $this->account($books, '300', '2026-06-10');
        $this->put(route('current-entity.update'), ['entity_id' => $books->id]);
        $this->assertSame(['300', null], [$this->widgets()['have']['total'], $this->widgets()['have']['change']]);
    }

    public function test_this_month_next_to_the_usual_one(): void
    {
        $this->assertNull($this->widgets()['month']['usual']);

        $this->record('income', '4010', '3000', '2026-04-25');
        $this->record('expense', '5110', '1000', '2026-04-26');
        $this->record('expense', '5110', '500', '2026-05-26');
        $this->record('expense', '5110', '80', '2026-06-05');
        $this->record('expense', '5110', '20', '2026-06-20'); // not yet

        $month = $this->widgets()['month'];
        $this->assertSame(['0', '80', '-80'], [$month['in'], $month['out'], $month['left']]);
        // April and May; March had nothing recorded, so it is no month of ours.
        $this->assertSame(['in' => '1500', 'out' => '750', 'left' => '750', 'months' => 2], $month['usual']);
    }

    public function test_the_budget_lines_closest_to_their_limit_come_first(): void
    {
        $this->assertSame([], $this->widgets()['budget']['lines']);
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => 'Plan'])->assertSessionHasNoErrors();
        $version = BudgetVersion::query()->sole();
        $line = fn (string $code) => PnlLine::query()->where('code', $code)->value('id');
        $this->put(route('budgets.save', $version), ['entity_id' => $this->ours->id, 'cells' => [
            $line('food') => ['2026-06' => '400'], $line('housing') => ['2026-06' => '900'], $line('health') => ['2026-06' => '50'], $line('income') => ['2026-06' => '10'],
        ]])->assertSessionHasNoErrors();
        $this->record('expense', '5110', '300', '2026-06-02');
        $this->record('expense', '5010', '910', '2026-06-02');

        $lines = $this->widgets()['budget']['lines'];
        $this->assertSame([['Housing', 101, true], ['Food', 75, false], ['Health', 0, false]], array_map(fn (array $l) => [$l['name'], $l['percent'], $l['over']], $lines));
    }

    public function test_what_is_due_and_whether_the_account_covers_it(): void
    {
        $commit = fn (string $name, string $amount, string $date) => $this->post(route('finance.commitments.store'), ['entity_id' => $this->ours->id, 'type' => 'expense', 'description' => $name, 'money_account_id' => $this->bank->id,
            'category_id' => $this->category('5010'), 'amount' => $amount, 'every_months' => 1, 'next_date' => $date, 'payment_method' => 'direct_debit', 'responsible_ids' => [$this->theOwner()->id]])->assertSessionHasNoErrors();
        $commit('Rent', '900', '2026-06-27');
        $commit('Later', '5', '2026-07-10');

        $due = $this->widgets()['due'];
        $this->assertSame(['Rent'], array_column($due['coming'], 'name'));
        $this->assertSame([[], true], [$due['short'], $due['checked']]);

        // Twelve days away: beyond the calendar's own week, still warned about here.
        $commit('School', '300', '2026-06-26');
        $this->assertSame(['200'], array_column($this->widgets()['due']['short'], 'short'));
        $this->assertSame([], array_filter(array_column($this->get(route('finance.payments.index'))->inertiaProps('accounts') ?? [], 'short')));
    }

    public function test_each_person_sees_what_is_theirs_to_see(): void
    {
        $mine = $this->books('MINE');
        $this->account($mine, '77', '2026-05-01', 'Secret');
        app(BankInbox::class)->importLines($this->bank, [['date' => '2026-06-14', 'amount' => '-12', 'description' => 'BAKERY', 'reference' => 'R1', 'counterparty' => null]], 's', [], $this->theOwner());

        $adult = $this->family(SystemRole::Adult, $this->ours);
        $this->assertSame('1000', $this->widgets($adult)['have']['total']);
        $this->assertSame(1, $this->get(route('dashboard'))->inertiaProps('inboxCounts')['bank']);
        $this->assertSame('1077', $this->widgets()['have']['total']);

        $viewer = $this->widgets($this->family(SystemRole::Viewer, $this->ours));
        $this->assertSame('1000', $viewer['have']['total']);
        $this->assertNull($viewer['to_sort']);

        // Signed in, nothing given yet.
        $this->assertSame([], array_filter($this->widgets(User::factory()->create())));
    }

    public function test_a_widget_goes_with_its_module(): void
    {
        Settings::set(Modules::KEY, [Module::Budgets->value => false, Module::Commitments->value => false]);
        $widgets = $this->widgets();
        $this->assertNull($widgets['budget']);
        $this->assertNull($widgets['due']);
        $this->assertNotNull($widgets['have']);
    }
}
