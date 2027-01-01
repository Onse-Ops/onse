<?php

namespace Tests\Feature\Modules;

use App\Enums\JournalStatus;
use App\Ledger\Ledger;
use App\Ledger\Operations\RecordManualJournal;
use App\Ledger\Rules\PostingRules;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PostingRule;
use App\Models\User;
use App\Models\WalletRule;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\FinanceContext;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

/** Without the accountant's tools the books keep working, and keep every protection. */
class AccountingModuleTest extends LedgerTestCase
{
    private Entity $home;

    private MoneyAccount $bank;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-10 09:00'));
        $this->home = $this->entity('HOME');
        $this->bank = $this->moneyAccount($this->home);
        $this->owner = $this->owner();
    }

    private function off(Module ...$modules): void
    {
        Settings::set(Modules::KEY, array_fill_keys(array_map(fn (Module $m) => $m->value, $modules), false));
        $this->app->forgetScopedInstances();
        $this->owner = $this->owner->fresh();
    }

    private function turnOff(): TestResponse
    {
        $response = $this->actingAs($this->owner->fresh())->put(route('modules.update', Module::Accounting), ['on' => false]);
        $this->app->forgetScopedInstances();
        $this->owner = $this->owner->fresh();

        return $response;
    }

    private function journal(bool $post): JournalEntry
    {
        return app(RecordManualJournal::class)->handle(['entity_id' => $this->home->id, 'date' => '2026-06-01', 'description' => 'Adjustment', 'lines' => [
            ['account_id' => $this->account($this->home, '6500')->id, 'side' => 'debit', 'amount' => '10', 'currency' => 'EUR'],
            ['account_id' => $this->account($this->home, '2550')->id, 'side' => 'credit', 'amount' => '10', 'currency' => 'EUR'],
        ]], $this->owner, $post);
    }

    private function rule(): PostingRule
    {
        $line = fn (string $side, string $code): array => ['side' => $side, 'account' => (string) $this->account($this->home, $code)->id, 'amount' => 'amount', 'currency' => '', 'rate' => '', 'counterparty' => '', 'description' => ''];
        $this->actingAs($this->owner)->post(route('finance.rules.store'), ['entity_id' => $this->home->id, 'name' => 'Rule', 'definition' => [
            'description' => '',
            'fields' => [['key' => 'amount', 'label' => 'Amount', 'kind' => 'amount', 'required' => true, 'currency' => '', 'help' => '']],
            'lines' => [$line('debit', '6800'), $line('credit', '2100')],
        ]])->assertSessionHasNoErrors();

        return PostingRule::query()->sole();
    }

    private function expense(string $date = '2026-06-02'): TestResponse
    {
        return $this->actingAs($this->owner)->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $this->home->id, 'date' => $date, 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->home, '6500')->id, 'amount' => '5', 'description' => 'Rent', 'post' => true,
        ]);
    }

    public function test_drafts_only_an_accountant_can_finish_block_it(): void
    {
        $draft = $this->journal(post: false);
        $this->turnOff()->assertSessionHasErrors('module');
        $this->assertTrue(Modules::on(Module::Accounting));
        $open = collect($this->actingAs($this->owner)->get(route('modules.index'))->inertiaProps()['list'])->firstWhere('key', 'accounting')['openWork'];
        $this->assertSame([1, 'Adjustment, 2026-06-01, HOME', route('finance.transactions.show', $draft)], [$open['total'], $open['items'][0]['label'], $open['items'][0]['url']]);
        $this->delete(route('finance.transactions.destroy', $draft))->assertSessionHasNoErrors();

        $rule = $this->rule();
        $this->post(route('finance.rules.entries.store', $rule), ['version_id' => $rule->current()->id, 'date' => '2026-06-01', 'values' => ['amount' => '10'], 'post' => false])->assertSessionHasNoErrors();
        $this->turnOff()->assertSessionHasErrors('module');
        $this->actingAs($this->owner)->delete(route('finance.transactions.destroy', JournalEntry::query()->sole()))->assertSessionHasNoErrors();

        // Any other draft can be finished without it.
        $this->expense()->assertSessionHasNoErrors();
        JournalEntry::query()->where('status', 'posted')->firstOrFail();
        $this->post(route('finance.transactions.store', 'expense'), ['entity_id' => $this->home->id, 'date' => '2026-06-02', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->home, '6500')->id, 'amount' => '7', 'description' => 'Later', 'post' => false])->assertSessionHasNoErrors();
        $this->turnOff()->assertSessionHasNoErrors();
        $this->assertFalse(Modules::on(Module::Accounting));
    }

    public function test_the_ordinary_books_go_on_and_a_manual_entry_stays_as_it_is(): void
    {
        $entry = $this->journal(post: true);
        $this->off(Module::Accounting);

        $this->expense()->assertSessionHasNoErrors();
        $this->assertSame(2, JournalEntry::query()->where('status', JournalStatus::Posted)->count());
        $this->get(route('finance.transactions.create', 'manual'))->assertForbidden();
        $this->post(route('finance.transactions.store', 'manual'), ['entity_id' => $this->home->id])->assertForbidden();

        $page = $this->get(route('finance.transactions.show', $entry))->assertOk()->inertiaProps();
        $this->assertSame([false, false, false], [$page['can']['reverse'], $page['can']['makeRule'], $page['can']['describe']]);
        $this->post(route('finance.transactions.reverse', $entry))->assertForbidden();
        $this->assertNull($entry->fresh()->reversedBy);
    }

    public function test_a_closed_month_stays_closed_for_everyone(): void
    {
        $this->actingAs($this->owner)->post(route('finance.periods.lock', $this->home), ['month' => '2026-05'])->assertSessionHasNoErrors();
        $this->assertTrue(app(Ledger::class)->isPeriodLocked($this->home, CarbonImmutable::parse('2026-05-10')));
        $this->off(Module::Accounting);

        $this->expense('2026-05-10')->assertSessionHasErrors(['date' => '2026-05 is closed for HOME. To reopen it, an owner first turns on “Accounting tools” in Settings → Modules.']);
        $this->post(route('finance.periods.unlock', $this->home), ['month' => '2026-05'])->assertNotFound();
        $this->assertTrue(app(Ledger::class)->isPeriodLocked($this->home, CarbonImmutable::parse('2026-05-10')));
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_posting_rules_are_offered_to_nobody(): void
    {
        $rule = $this->rule();
        $helper = User::factory()->create();
        $rule->sharedWith()->attach($helper);
        $seen = fn (): array => [
            count($this->actingAs($this->owner->fresh())->get(route('finance.transactions.index'))->assertOk()->inertiaProps()['rules']),
            count($this->actingAs($helper->fresh())->get(route('portal'))->assertOk()->inertiaProps()['recordings']['rules']),
        ];
        $this->assertSame([1, 1], $seen());

        $this->off(Module::Accounting);
        $this->assertSame([0, 0], $seen());
        $this->assertFalse(PostingRules::canUse($helper, $rule));
        $this->actingAs($helper)->post(route('finance.rules.entries.store', $rule), ['version_id' => $rule->current()->id, 'date' => '2026-06-01', 'values' => ['amount' => '1']])->assertNotFound();
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_categories_are_edited_without_it(): void
    {
        $this->off(Module::Accounting);
        $rent = $this->account($this->home, '6500');

        $this->actingAs($this->owner)->get(route('finance.categories.index'))->assertOk();
        $this->put(route('finance.categories.update', $rent), ['name' => 'Rent', 'pnl_line_id' => $rent->pnl_line_id, 'active' => true])->assertSessionHasNoErrors();
        $this->assertSame('Rent', $rent->fresh()->name);
        // Changing a balance-sheet account or the lines themselves is not possible any more.
        $this->put(route('finance.chart.update', $this->account($this->home, '2550')), ['name' => 'X', 'is_active' => true])->assertNotFound();
        $this->post(route('pnl.structure.store'), ['name' => 'X', 'kind' => 'line', 'type' => 'expense'])->assertNotFound();
    }

    public function test_accounts_of_modules_that_are_off_are_not_offered_without_it(): void
    {
        $codes = ['1300', '1450', '2100', '2200', '2310'];
        $offered = function () use ($codes): array {
            $options = FinanceContext::formOptions($this->owner->fresh());

            return array_values(array_filter($codes, fn (string $c) => in_array($this->account($this->home, $c)->id, array_column($options['expenseCategories'], 'id'), true)));
        };
        $this->assertSame($codes, $offered());

        // An accountant still finds them, whatever else is off.
        $this->off(Module::Invoicing, Module::Payroll);
        $this->assertSame($codes, $offered());
        $this->off(Module::Accounting);
        $this->assertSame($codes, $offered());

        $this->off(Module::Accounting, Module::Payroll);
        $this->assertSame(['1300', '1450', '2100', '2310'], $offered());
        $this->off(Module::Accounting, Module::Invoicing, Module::Payroll);
        $this->assertSame([], $offered());
        $ids = array_column(FinanceContext::formOptions($this->owner)['expenseCategories'], 'id');
        $this->assertContains($this->account($this->home, '6100')->id, $ids, 'salaries can be paid without payroll');
        $this->assertContains($this->account($this->home, '2550')->id, $ids);

        // What a commitment or a wallet rule is set to stays, or its form would look empty.
        $this->actingAs($this->owner)->post(route('finance.commitments.store'), [
            'entity_id' => $this->home->id, 'type' => 'expense', 'description' => 'Plan', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->home, '2100')->id,
            'amount' => '5', 'every_months' => 1, 'next_date' => '2026-06-12', 'payment_method' => 'transfer', 'responsible_ids' => [$this->owner->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['2100'], $offered());
        WalletRule::query()->create(['entity_id' => $this->home->id, 'name' => 'R', 'action' => 'expense', 'category_id' => $this->account($this->home, '2200')->id]);
        $this->assertSame(['2100', '2200'], $offered());

        // One in use stays, and picking a hidden one is still valid: the list is shorter, the rules are the same.
        $this->actingAs($this->owner)->post(route('finance.transactions.store', 'expense'), ['entity_id' => $this->home->id, 'date' => '2026-06-02', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->home, '2310')->id, 'amount' => '5', 'description' => 'VAT', 'post' => true])->assertSessionHasNoErrors();
        $this->assertSame(['2100', '2200', '2310'], $offered());
    }
}
