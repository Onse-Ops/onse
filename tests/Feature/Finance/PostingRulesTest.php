<?php

namespace Tests\Feature\Finance;

use App\Enums\AccountType;
use App\Enums\EntityStatus;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordManualJournal;
use App\Ledger\Rules\PostingRules;
use App\Ledger\Rules\RuleSubmissions;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PostingRule;
use App\Models\Role;
use App\Models\User;
use App\Notifications\EntryToReview;
use App\Notifications\ExpenseAwaitingApproval;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/** Posting rules: a form and the lines it becomes, who may use it, and what stays of it on the entry. */
class PostingRulesTest extends LedgerTestCase
{
    private const DATE = '2026-01-15';

    private Entity $bank;

    private User $owner;

    private MoneyAccount $eur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bank = $this->entity('BANK');
        $this->owner = $this->owner();
        $this->eur = $this->moneyAccount($this->bank);
        $this->rate('USD', '0.9');
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions, ?Entity $entity = null): User
    {
        $role = Role::query()->create(['name' => 'r'.uniqid(), 'label' => 'Test role']);
        $role->syncPermissions($permissions);

        return $this->userWithRole($role->name, $entity ?? $this->bank);
    }

    /** @return array<string, mixed> */
    private function f(string $key, string $kind = 'amount', string $currency = '', bool $required = true): array
    {
        return ['key' => $key, 'label' => ucfirst($key), 'kind' => $kind, 'required' => $required, 'currency' => $currency, 'help' => ''];
    }

    /** @return array<string, string> */
    private function l(string $side, string|int $account, string $amount = '', string $currency = '', string $rate = '', string $counterparty = ''): array
    {
        return ['side' => $side, 'account' => (string) $account, 'amount' => $amount, 'currency' => $currency, 'rate' => $rate, 'counterparty' => $counterparty, 'description' => ''];
    }

    private function acc(string $code): int
    {
        return $this->account($this->bank, $code)->id;
    }

    /** A header with one account per currency, as finance would add it in the chart. */
    private function group(string $code, string $name): int
    {
        $this->actingAs($this->owner);
        $post = fn (array $over) => $this->post(route('finance.chart.store'), ['entity_id' => $this->bank->id, 'type' => 'liability', 'is_postable' => true, ...$over])->assertSessionHasNoErrors();
        $post(['code' => $code, 'name' => $name, 'is_postable' => false]);
        $id = $this->acc($code);
        foreach (['EUR', 'USD'] as $c) {
            $post(['code' => $code.'-'.$c, 'name' => "$name $c", 'parent_id' => $id, 'currency_code' => $c]);
        }

        return $id;
    }

    /** @return array<string, mixed> the bank's swap: client sells, pays a fee, receives another currency */
    private function swapRule(): array
    {
        $clients = $this->group('2600', 'Client funds');
        $position = $this->group('2700', 'Swap position');

        return [
            'description' => 'Swap {sold} to {bought}',
            'fields' => [$this->f('sold_in', 'currency'), $this->f('bought_in', 'currency'), $this->f('sold', currency: '@sold_in'),
                $this->f('bought', currency: '@bought_in'), $this->f('fee', currency: '@sold_in', required: false), $this->f('market_rate', 'number')],
            'lines' => [
                $this->l('debit', "group:$clients", 'sold'),
                $this->l('credit', $this->acc('4200'), 'fee'),
                $this->l('credit', "group:$position", 'sold - fee'),
                $this->l('debit', "group:$position", 'bought', rate: '1 / market_rate'),
                $this->l('credit', "group:$clients", 'bought', rate: '1 / market_rate'),
            ],
        ];
    }

    /** @param array<string, mixed> $over */
    private function rule(array $definition, array $over = []): PostingRule
    {
        $this->actingAs($this->owner)->post(route('finance.rules.store'), ['entity_id' => $this->bank->id, 'name' => 'Rule', 'definition' => $definition, ...$over])
            ->assertSessionHasNoErrors()->assertRedirect(route('finance.rules.index'));

        return PostingRule::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> cost paid from a chosen account */
    private function cost(string $amount = 'amount'): array
    {
        return ['description' => '', 'fields' => [$this->f('account', 'account'), $this->f('amount', currency: '@account')],
            'lines' => [$this->l('debit', $this->acc('6800'), $amount), $this->l('credit', '@account', $amount)]];
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<string, mixed>  $over
     */
    private function record(PostingRule $rule, array $values, array $over = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post(route('finance.rules.entries.store', $rule), [
            'version_id' => $rule->refresh()->current()->id, 'date' => self::DATE, 'values' => $values, 'post' => true, ...$over,
        ]);
    }

    /** @return list<array{string, string, string, string, string}> code, debit, credit, amount, currency */
    private function lines(JournalEntry $entry): array
    {
        return $entry->lines()->with('account')->get()->map(fn ($l) => [
            $l->account->code, rtrim(rtrim($l->debit, '0'), '.'), rtrim(rtrim($l->credit, '0'), '.'), rtrim(rtrim($l->amount, '0'), '.'), $l->currency_code,
        ])->all();
    }

    private function last(): JournalEntry
    {
        return JournalEntry::query()->latest('id')->firstOrFail();
    }

    public function test_a_client_swap_with_a_fee_books_every_leg(): void
    {
        $rule = $this->rule($this->swapRule());
        $values = ['sold_in' => 'EUR', 'bought_in' => 'USD', 'sold' => '1000', 'bought' => '1072.61', 'fee' => '5', 'market_rate' => '1.08'];

        // The preview shows the same entry and saves nothing.
        $this->postJson(route('finance.rules.entries.preview', $rule), ['version_id' => $rule->current()->id, 'date' => self::DATE, 'values' => $values])
            ->assertOk()->assertJsonPath('total', '1993.16')->assertJsonPath('description', 'Swap 1000 EUR to 1072.61 USD')
            ->assertJsonCount(5, 'lines')->assertJsonPath('lines.3.debit', '993.16')->assertJsonPath('lines.3.amount', '1072.61');
        $this->assertSame(0, JournalEntry::query()->count());

        $this->record($rule, $values)->assertSessionHasNoErrors();
        $entry = $this->last();
        $this->assertTrue($entry->isPosted());
        $this->assertSame(JournalType::Rule, $entry->type);
        $this->assertSame('Swap 1000 EUR to 1072.61 USD', $entry->description);
        $this->assertSame([
            ['2600-EUR', '1000', '0', '1000', 'EUR'],
            ['4200', '0', '5', '5', 'EUR'],
            ['2700-EUR', '0', '995', '995', 'EUR'],
            ['2700-USD', '993.16', '0', '1072.61', 'USD'],
            ['2600-USD', '0', '993.16', '1072.61', 'USD'],
        ], $this->lines($entry));

        // Without a fee its line is left out, and the same rule works the other way round.
        $this->record($rule, ['sold_in' => 'USD', 'bought_in' => 'EUR', 'sold' => '100', 'bought' => '92', 'fee' => '', 'market_rate' => '1.08'])->assertSessionHasNoErrors();
        $this->assertSame([
            ['2600-USD', '90', '0', '100', 'USD'],
            ['2700-USD', '0', '90', '100', 'USD'],
            ['2700-EUR', '92', '0', '92', 'EUR'],
            ['2600-EUR', '0', '92', '92', 'EUR'],
        ], $this->lines($this->last()));
        // A currency the client funds aren't kept in.
        $this->rate('GBP', '1.15');
        $this->record($rule, [...$values, 'bought_in' => 'GBP'])->assertSessionHasErrors('lines.3.account_id');
    }

    public function test_the_remainder_goes_to_the_side_that_needs_it(): void
    {
        $usd = $this->moneyAccount($this->bank, 'USD', name: 'Dollars');
        $rule = $this->rule(['description' => '', 'fields' => [$this->f('from', 'account'), $this->f('to', 'account'), $this->f('sold', currency: '@from'), $this->f('bought', currency: '@to')],
            'lines' => [$this->l('debit', '@to', 'bought'), $this->l('credit', '@from', 'sold'), $this->l('balance', $this->acc('7100'))]]);
        $values = ['from' => (string) $this->eur->id, 'to' => (string) $usd->id, 'bought' => '100'];

        $this->record($rule, [...$values, 'sold' => '92'])->assertSessionHasNoErrors();
        $this->assertSame(['7100', '2', '0', '2', 'EUR'], $this->lines($this->last())[2]);
        $this->record($rule, [...$values, 'sold' => '89'])->assertSessionHasNoErrors();
        $this->assertSame(['7100', '0', '1', '1', 'EUR'], $this->lines($this->last())[2]);
        // Nothing left: no line for it.
        $this->record($rule, [...$values, 'sold' => '90'])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->lines($this->last()));
    }

    public function test_values_are_checked_against_their_fields(): void
    {
        $rule = $this->rule($this->cost('amount - 10'));
        $account = (string) $this->eur->id;
        $foreign = $this->moneyAccount($this->entity('OTHER'));

        foreach ([
            [['account' => $account, 'amount' => ''], 'values.amount'],
            [['account' => $account, 'amount' => '-20'], 'values.amount'],
            [['account' => $account, 'amount' => '20.123'], 'values.amount'],
            [['account' => $account, 'amount' => '1,000'], 'values.amount'],
            [['account' => $account, 'amount' => ['x']], 'values.amount'],
            [['account' => (string) $foreign->id, 'amount' => '20'], 'values.account'],
            [['account' => $account, 'amount' => '5'], 'lines.0.amount'], // comes out negative
            [['account' => $account, 'amount' => '10'], 'lines'], // nothing to book
        ] as [$values, $field]) {
            $this->record($rule, $values)->assertSessionHasErrors($field);
        }
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_an_amount_never_changes_currency_silently(): void
    {
        // Dollars onto an account kept in euros: refused, not read as euros.
        $rule = $this->rule(['description' => '', 'fields' => [$this->f('amount', currency: 'USD')],
            'lines' => [$this->l('debit', $this->acc('6800'), 'amount'), $this->l('credit', $this->eur->gl_account_id, 'amount')]]);
        $this->record($rule, ['amount' => '10'])->assertSessionHasErrors('lines.1.account_id');
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_a_broken_rule_is_not_saved(): void
    {
        $ic = GlAccount::query()->create(['entity_id' => $this->bank->id, 'code' => '1401', 'name' => 'Due', 'type' => 'asset', 'counterpart_entity_id' => $this->entity('SIS')->id]);
        $good = $this->cost();
        $with = fn (string $path, mixed $value) => tap($good, function (&$d) use ($path, $value) {
            data_set($d, $path, $value);
        });

        foreach ([
            [$with('lines.0.amount', 'amount -'), 'definition.lines.0.amount'],
            [$with('lines.0.amount', 'amount; DROP'), 'definition.lines.0.amount'],
            [$with('lines.0.amount', 'fee'), 'definition.lines.0.amount'],
            [$with('lines.0.amount', 'account'), 'definition.lines.0.amount'],
            [$with('lines.0.amount', ''), 'definition.lines.0.amount'],
            [$with('lines.0.account', (string) $ic->id), 'definition.lines.0.account'],
            [$with('lines.0.account', (string) $this->acc('6000')), 'definition.lines.0.account'],
            [$with('lines.0.account', 'group:'.$this->acc('6000')), 'definition.lines.0.account'],
            [$with('lines.0.account', (string) $this->account($this->entity('ELSE'), '6800')->id), 'definition.lines.0.account'],
            [$with('fields.1.key', 'account'), 'definition.fields.0.key'],
            [$with('fields.1.key', '1st'), 'definition.fields.1.key'],
            [$with('fields.1.currency', '@nope'), 'definition.fields.1.currency'],
            [[...$good, 'lines' => [$good['lines'][0]]], 'definition.lines'],
            [[...$good, 'lines' => [$this->l('balance', $this->acc('6800')), $this->l('balance', $this->acc('7100'))]], 'definition.lines.1.side'],
        ] as [$definition, $field]) {
            $this->actingAs($this->owner)->post(route('finance.rules.store'), ['entity_id' => $this->bank->id, 'name' => 'Bad', 'definition' => $definition])->assertSessionHasErrors($field);
        }
        $this->assertSame(0, PostingRule::query()->count());
    }

    public function test_editing_keeps_versions_and_refuses_a_stale_form(): void
    {
        $rule = $this->rule($this->cost());
        $old = $rule->current();
        $values = ['account' => (string) $this->eur->id, 'amount' => '20'];
        $this->record($rule, $values, ['post' => false])->assertSessionHasNoErrors();
        $draft = $this->last();

        $update = fn (array $over) => $this->actingAs($this->owner)->put(route('finance.rules.update', $rule), ['name' => 'Rule', 'version' => 1, 'definition' => $this->cost(), ...$over]);
        // Renaming is not a new version; other lines are.
        $update(['name' => 'Bank costs'])->assertSessionHasNoErrors();
        $this->assertSame(1, $rule->refresh()->version);
        $update(['definition' => $this->cost('amount * 2')])->assertSessionHasNoErrors();
        $this->assertSame(2, $rule->refresh()->version);
        $this->assertSame('amount', $old->refresh()->definition['lines'][0]['amount']);
        // Someone still on version 1 neither overwrites it nor books by it unseen.
        $update(['definition' => $this->cost('amount * 3')])->assertSessionHasErrors('definition');
        $this->record($rule, $values, ['version_id' => $old->id])->assertSessionHasErrors('entry');

        // The draft reopens in the rule's form with what was typed, and says the rule changed.
        $this->get(route('finance.transactions.edit', [$draft, 'back' => 'drafts']))->assertRedirect(route('finance.rules.entries.edit', ['entry' => $draft->id, 'back' => 'drafts']));
        $this->get(route('finance.rules.entries.edit', $draft))->assertInertia(fn (Assert $p) => $p->component('finance/rules/record')
            ->where('entry.values.amount', '20')->where('entry.ruleChanged', true)->where('entry.description', ''));
        $this->get(route('finance.transactions.show', $draft))->assertInertia(fn (Assert $p) => $p->where('rule.version', 1)->where('rule.values.0.value', 'Bank')->where('can.edit', true));
        $this->put(route('finance.rules.entries.update', $draft), ['version_id' => $rule->current()->id, 'date' => self::DATE, 'values' => $values, 'post' => true])->assertSessionHasNoErrors();
        $this->assertSame(['6800', '40', '0', '40', 'EUR'], $this->lines($draft->refresh())[0]);
        $this->assertTrue($draft->isPosted());
        // Posted: no more form, but it reverses like any other entry.
        $this->get(route('finance.rules.entries.edit', $draft))->assertStatus(409);
        $this->post(route('finance.transactions.reverse', $draft), ['reason' => 'Wrong'])->assertSessionHasNoErrors();
    }

    public function test_a_rule_with_entries_is_turned_off_not_deleted(): void
    {
        $rule = $this->rule($this->cost());
        $this->record($rule, ['account' => (string) $this->eur->id, 'amount' => '20'], ['post' => false]);
        $this->delete(route('finance.rules.destroy', $rule))->assertSessionHasErrors('rule');

        $this->put(route('finance.rules.update', $rule), ['name' => 'Rule', 'is_active' => false, 'definition' => $this->cost()])->assertSessionHasNoErrors();
        $this->get(route('finance.rules.entries.create', $rule))->assertForbidden();
        $this->record($rule, ['account' => (string) $this->eur->id, 'amount' => '20'])->assertForbidden();

        $unused = $this->rule($this->cost(), ['name' => 'Unused']);
        $this->delete(route('finance.rules.destroy', $unused))->assertSessionHasNoErrors();
        $this->assertNull(PostingRule::query()->find($unused->id));
    }

    public function test_finance_uses_rules_but_only_journal_rights_change_them(): void
    {
        $rule = $this->rule($this->cost());
        $clerk = $this->userWith([Permission::FinanceView->value, Permission::FinancePost->value]);
        $values = ['account' => (string) $this->eur->id, 'amount' => '20'];

        // No manual journals, yet a difficult entry goes into the books by the rule.
        $this->record($rule, $values, as: $clerk)->assertSessionHasNoErrors();
        $this->assertTrue($this->last()->isPosted());
        $this->get(route('finance.transactions.index'))->assertInertia(fn (Assert $p) => $p->has('rules', 1));
        $this->get(route('finance.rules.index'))->assertInertia(fn (Assert $p) => $p->where('rules.0.can', ['use' => true, 'edit' => false])->where('canCreate', false));
        $this->get(route('finance.rules.create'))->assertForbidden();
        $this->get(route('finance.rules.edit', $rule))->assertForbidden();
        $this->put(route('finance.rules.update', $rule), ['name' => 'X', 'definition' => $this->cost()])->assertForbidden();
        $this->delete(route('finance.rules.destroy', $rule))->assertForbidden();
        $this->postJson(route('finance.rules.preview'), ['entity_id' => $this->bank->id, 'definition' => $this->cost(), 'date' => self::DATE])->assertForbidden();

        // Another company's finance has nothing to do with it.
        $other = $this->entity('OTHER');
        $stranger = $this->userWith([Permission::FinanceView->value, Permission::FinancePost->value, Permission::FinanceJournalManual->value], $other);
        $this->record($rule, $values, as: $stranger)->assertForbidden();
        $this->get(route('finance.rules.index'))->assertInertia(fn (Assert $p) => $p->has('rules', 0));
        $this->get(route('finance.rules.edit', $rule))->assertForbidden();
        $this->get(route('finance.rules.create', ['entry' => $this->last()->id]))->assertForbidden();
    }

    public function test_an_employee_sends_it_in_and_finance_posts_it(): void
    {
        Storage::fake((string) config('filesystems.documents'));
        Notification::fake();
        $employee = User::factory()->create();
        $clerk = $this->userWith([Permission::FinanceView->value, Permission::FinancePost->value]);
        $rule = $this->rule($this->cost(), ['user_ids' => [$employee->id]]);
        $values = ['account' => (string) $this->eur->id, 'amount' => '20'];

        $this->actingAs($employee)->get(route('portal'))->assertInertia(fn (Assert $p) => $p->has('recordings.rules', 1)->has('recordings.sent', 0));
        $this->get(route('finance.rules.entries.create', $rule))->assertInertia(fn (Assert $p) => $p->where('mayPost', false)->where('mayPreview', false)
            ->where('moneyAccounts.0', ['id' => $this->eur->id, 'name' => 'Bank', 'currency' => 'EUR'])->has('counterparties', 0));
        $this->postJson(route('finance.rules.entries.preview', $rule), ['version_id' => $rule->current()->id, 'date' => self::DATE, 'values' => $values])->assertForbidden();

        // Asking to post doesn't post.
        $this->record($rule, $values, ['files' => [UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')]], $employee)->assertRedirect(route('portal'));
        $entry = $this->last();
        $this->assertSame(JournalStatus::Draft, $entry->status);
        $this->assertSame('receipt.pdf', $entry->attachments()->sole()->original_name);
        Notification::assertSentTo([$clerk, $this->owner], EntryToReview::class);
        Notification::assertNotSentTo($employee, EntryToReview::class);
        $this->get(route('portal'))->assertInertia(fn (Assert $p) => $p->where('recordings.sent.0.status', 'waiting'));
        // The books stay closed to them.
        $this->get(route('finance.transactions.show', $entry))->assertForbidden();
        $this->get(route('finance.rules.entries.edit', $entry))->assertForbidden();
        $this->post(route('finance.transactions.post', $entry))->assertForbidden();

        $this->actingAs($clerk)->post(route('finance.transactions.post', $entry))->assertSessionHasNoErrors();
        $this->assertTrue($entry->refresh()->isPosted());
        $this->actingAs($employee)->get(route('portal'))->assertInertia(fn (Assert $p) => $p->where('recordings.sent.0.status', 'posted'));

        // No longer shared: the form is closed again.
        $this->actingAs($this->owner)->put(route('finance.rules.update', $rule), ['name' => 'Rule', 'definition' => $this->cost(), 'user_ids' => []])->assertSessionHasNoErrors();
        $this->actingAs($employee)->get(route('finance.rules.entries.create', $rule))->assertForbidden();
    }

    public function test_the_rules_own_limit_needs_a_second_person(): void
    {
        Notification::fake();
        $approver = $this->userWith([Permission::FinanceView->value, Permission::FinancePost->value, Permission::FinanceApprove->value]);
        $rule = $this->rule($this->cost(), ['approval_limit' => '100']);
        $values = fn (string $amount) => ['account' => (string) $this->eur->id, 'amount' => $amount];

        $this->record($rule, $values('100'))->assertSessionHasNoErrors();
        $this->assertTrue($this->last()->isPosted());
        $this->record($rule, $values('100.01'))->assertSessionHasNoErrors();
        $held = $this->last();
        $this->assertFalse($held->isPosted());
        Notification::assertSentTo($approver, ExpenseAwaitingApproval::class);
        $this->post(route('finance.transactions.post', $held))->assertSessionHasErrors('post');
        $this->actingAs($approver)->post(route('finance.transactions.post', $held))->assertSessionHasNoErrors();

        // 0 = every entry.
        $this->actingAs($this->owner)->put(route('finance.rules.update', $rule), ['name' => 'Rule', 'definition' => $this->cost(), 'approval_limit' => '0'])->assertSessionHasNoErrors();
        $this->record($rule, $values('1'));
        $this->assertFalse($this->last()->isPosted());
    }

    public function test_a_rule_starts_from_an_entry_recorded_by_hand(): void
    {
        $party = Counterparty::query()->create(['name' => 'Client', 'kind' => 'customer']);
        $gl = $this->eur->gl_account_id;
        $entry = app(RecordManualJournal::class)->handle(['entity_id' => $this->bank->id, 'date' => self::DATE, 'description' => 'Payout', 'lines' => [
            ['account_id' => $this->acc('4100'), 'side' => 'credit', 'amount' => '1000', 'counterparty_id' => $party->id],
            ['account_id' => $this->acc('6800'), 'side' => 'debit', 'amount' => '5'],
            ['account_id' => $gl, 'side' => 'debit', 'amount' => '995'],
        ]], $this->owner, true);

        $start = null;
        $this->actingAs($this->owner)->get(route('finance.rules.create', ['entry' => $entry->id]))->assertOk()
            ->assertInertia(function (Assert $p) use (&$start) {
                $start = $p->toArray()['props']['start'];
            });
        $this->assertSame(['amount_1', 'amount_2', 'amount_1 - amount_2'], array_column($start['definition']['lines'], 'amount'));

        // As offered it makes the same entry again.
        $rule = $this->rule($start['definition']);
        $this->record($rule, $start['values'])->assertSessionHasNoErrors();
        $copy = $this->last();
        $this->assertNotSame($entry->id, $copy->id);
        $this->assertSame($this->lines($entry), $this->lines($copy));
        $this->assertSame($party->id, $copy->lines()->first()->counterparty_id);
    }

    public function test_a_foreign_entry_with_exchange_difference_starts_a_rule_too(): void
    {
        $usd = $this->moneyAccount($this->bank, 'USD', name: 'Dollars');
        $entry = app(RecordManualJournal::class)->handle(['entity_id' => $this->bank->id, 'date' => self::DATE, 'description' => 'Exchange', 'lines' => [
            ['account_id' => $usd->gl_account_id, 'side' => 'debit', 'amount' => '100', 'rate' => '0.91'],
            ['account_id' => $this->eur->gl_account_id, 'side' => 'credit', 'amount' => '92'],
            ['account_id' => $this->acc('7100'), 'side' => 'debit', 'amount' => '1'],
        ]], $this->owner, true);
        $start = null;
        $this->actingAs($this->owner)->get(route('finance.rules.create', ['entry' => $entry->id]))->assertInertia(function (Assert $p) use (&$start) {
            $start = $p->toArray()['props']['start'];
        });
        $rule = $this->rule($start['definition']);
        $this->record($rule, $start['values'])->assertSessionHasNoErrors();
        $this->assertSame($this->lines($entry), $this->lines($this->last()));
        // The rate left empty: the stored one (0.9), and the difference follows.
        $this->record($rule, [...$start['values'], 'rate_usd' => ''])->assertSessionHasNoErrors();
        $this->assertSame('90', $this->lines($this->last())[0][1]);
        $this->assertSame('2', $this->lines($this->last())[2][1]);
    }

    public function test_the_ready_made_rules_can_be_saved_and_used(): void
    {
        $usd = $this->moneyAccount($this->bank, 'USD', name: 'Dollars');
        $ready = null;
        $this->actingAs($this->owner)->get(route('finance.rules.create'))->assertInertia(function (Assert $p) use (&$ready) {
            $ready = $p->toArray()['props']['readyMade'];
        });
        $eur = (string) $this->eur->id;
        $values = [
            'loan' => ['account' => $eur, 'total' => '1100', 'interest' => '100'],
            'exchange' => ['from' => $eur, 'to' => (string) $usd->id, 'sold' => '95', 'fee' => '3', 'bought' => '100'],
            'payout' => ['account' => $eur, 'sales' => '500', 'fees' => '12.5'],
        ];
        $this->assertSame(array_keys($values), array_column($ready, 'key'));
        foreach ($ready as $r) {
            foreach ($r['definition']['lines'] as &$line) {
                $line['account'] = str_starts_with($line['account'], 'code:') ? (string) $this->acc(substr($line['account'], 5)) : $line['account'];
            }
            unset($line);
            $this->record($this->rule($r['definition'], ['name' => $r['name']]), $values[$r['key']])->assertSessionHasNoErrors();
            $this->assertTrue($this->last()->isPosted(), $r['key']);
        }
        $this->assertSame(3, JournalEntry::query()->count());
    }

    public function test_trying_an_unsaved_rule_says_what_is_wrong(): void
    {
        $this->actingAs($this->owner);
        $try = fn (array $definition, array $values) => $this->postJson(route('finance.rules.preview'), ['entity_id' => $this->bank->id, 'name' => 'New', 'definition' => $definition, 'values' => $values, 'date' => self::DATE]);
        $values = ['account' => (string) $this->eur->id, 'amount' => '20'];

        $try($this->cost(), $values)->assertOk()->assertJsonPath('total', '20')->assertJsonPath('description', 'New');
        $try($this->cost('amount / 0'), $values)->assertStatus(422)->assertJsonValidationErrors('lines.0.amount');
        $try($this->cost('amount +'), $values)->assertStatus(422)->assertJsonValidationErrors('definition.lines.0.amount');
        $this->assertSame(0, PostingRule::query()->count() + JournalEntry::query()->count());
    }

    public function test_sharing_accepts_people_only_and_can_use_follows_the_account(): void
    {
        $gone = User::factory()->create(['is_active' => false]);
        $this->actingAs($this->owner)->post(route('finance.rules.store'), ['entity_id' => $this->bank->id, 'name' => 'R', 'definition' => $this->cost(), 'user_ids' => [$gone->id]])
            ->assertSessionHasErrors('user_ids');

        $employee = User::factory()->create();
        $rule = $this->rule($this->cost(), ['user_ids' => [$employee->id]]);
        $this->assertTrue(PostingRules::canUse($employee, $rule));
        $employee->forceFill(['is_active' => false])->save();
        $this->assertFalse(PostingRules::canUse($employee->refresh(), $rule));
    }

    public function test_a_rule_whose_account_was_closed_can_still_be_turned_off(): void
    {
        $rule = $this->rule($this->cost());
        GlAccount::query()->whereKey($this->acc('6800'))->update(['is_active' => false]);
        $update = fn (array $over) => $this->actingAs($this->owner)->put(route('finance.rules.update', $rule), ['name' => 'Rule', 'definition' => $this->cost(), ...$over]);

        $update(['definition' => $this->cost('amount * 2')])->assertSessionHasErrors('definition.lines.0.account');
        $update(['name' => 'Closed', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($rule->refresh()->is_active);
        $this->assertSame([1, 'Closed'], [$rule->version, $rule->name]);
        $update(['is_active' => true])->assertSessionHasErrors('definition.lines.0.account');
    }

    public function test_an_entry_always_has_a_description(): void
    {
        $definition = [...$this->cost(), 'description' => '{note}'];
        $definition['fields'][] = $this->f('note', 'text', required: false);
        $rule = $this->rule($definition);
        $this->record($rule, ['account' => (string) $this->eur->id, 'amount' => '5', 'note' => ''])->assertSessionHasNoErrors();
        $this->assertSame('Rule', $this->last()->description);
        $this->record($rule, ['account' => (string) $this->eur->id, 'amount' => '5', 'note' => 'Card'])->assertSessionHasNoErrors();
        $this->assertSame('Card', $this->last()->description);
    }

    public function test_one_currency_at_two_rates_starts_a_rule_with_two_rates(): void
    {
        $usd = $this->moneyAccount($this->bank, 'USD', name: 'Dollars');
        $entry = app(RecordManualJournal::class)->handle(['entity_id' => $this->bank->id, 'date' => self::DATE, 'description' => 'Paid', 'lines' => [
            ['account_id' => $usd->gl_account_id, 'side' => 'debit', 'amount' => '100', 'rate' => '0.92'],
            ['account_id' => $this->acc('4100'), 'side' => 'credit', 'amount' => '100', 'currency' => 'USD', 'rate' => '0.9'],
            ['account_id' => $this->acc('7100'), 'side' => 'credit', 'amount' => '2'],
        ]], $this->owner, true);
        $start = null;
        $this->actingAs($this->owner)->get(route('finance.rules.create', ['entry' => $entry->id]))->assertInertia(function (Assert $p) use (&$start) {
            $start = $p->toArray()['props']['start'];
        });
        $this->assertSame('0.92', $start['values']['rate_usd']);
        $this->assertSame('0.9', $start['values']['rate_usd_2']);
        $this->record($this->rule($start['definition']), $start['values'])->assertSessionHasNoErrors();
        $this->assertSame($this->lines($entry), $this->lines($this->last()));
    }

    public function test_a_rule_changed_while_the_form_is_sent_books_nothing(): void
    {
        $rule = $this->rule($this->cost());
        $version = $rule->current();
        $values = ['account' => (string) $this->eur->id, 'amount' => '5'];
        $submit = fn (User $as) => app(RuleSubmissions::class)->submit($rule, $version, CarbonImmutable::parse(self::DATE), null, $values, $as, true, []);
        $refused = function (User $as) use ($submit) {
            try {
                $submit($as);
                $this->fail('Booked by an outdated rule.');
            } catch (LedgerException $e) {
                $this->assertSame('entry', $e->field);
            }
        };

        // $rule and $version were read before each change, as in a racing request.
        PostingRule::query()->whereKey($rule->id)->update(['version' => 2]);
        $refused($this->owner);
        PostingRule::query()->whereKey($rule->id)->update(['version' => 1, 'is_active' => false]);
        $refused($this->owner);
        PostingRule::query()->whereKey($rule->id)->update(['is_active' => true]);
        $refused(User::factory()->create()); // no longer shared
        $this->assertSame(0, JournalEntry::query()->count());
        $this->assertTrue($submit($this->owner)->isPosted());
    }

    public function test_a_mail_outage_does_not_fail_what_was_saved(): void
    {
        $employee = User::factory()->create();
        $rule = $this->rule($this->cost(), ['user_ids' => [$employee->id]]);
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->record($rule, ['account' => (string) $this->eur->id, 'amount' => '5'], as: $employee)->assertRedirect(route('portal'))->assertSessionHasNoErrors();
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_a_dormant_company_stays_chosen_when_starting_from_its_entry(): void
    {
        $this->entity('AAA');
        $this->record($this->rule($this->cost()), ['account' => (string) $this->eur->id, 'amount' => '5']);
        $entry = app(RecordManualJournal::class)->handle(['entity_id' => $this->bank->id, 'date' => self::DATE, 'description' => 'Fee', 'lines' => [
            ['account_id' => $this->acc('6800'), 'side' => 'debit', 'amount' => '5'], ['account_id' => $this->eur->gl_account_id, 'side' => 'credit', 'amount' => '5'],
        ]], $this->owner, true);
        $this->bank->forceFill(['status' => EntityStatus::Dormant])->save();
        $this->get(route('finance.rules.create', ['entry' => $entry->id]))->assertInertia(fn (Assert $p) => $p->where('defaultEntityId', $this->bank->id)
            ->where('entities', fn ($all) => collect($all)->contains('id', $this->bank->id)));
        $this->get(route('finance.rules.create'))->assertInertia(fn (Assert $p) => $p->where('entities', fn ($all) => ! collect($all)->contains('id', $this->bank->id)));
    }

    public function test_accounts_kept_in_one_currency_are_no_everyday_category(): void
    {
        $this->group('2600', 'Client funds');
        $this->assertFalse(GlAccount::query()->categories(AccountType::Expense)->where('code', 'like', '2600%')->exists());
    }
}
