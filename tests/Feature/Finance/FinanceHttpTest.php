<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class FinanceHttpTest extends LedgerTestCase
{
    private function expensePayload(Entity $entity, MoneyAccount $bank, array $overrides = []): array
    {
        return array_merge([
            'entity_id' => $entity->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($entity, '6400')->id, 'amount' => '25.50', 'description' => 'Notion',
        ], $overrides);
    }

    public function test_finance_user_records_and_posts_an_expense(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $finance = $this->userWithRole(SystemRole::Finance);

        $this->actingAs($finance)->get(route('finance.transactions.create', 'expense'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('finance/transactions/form')->where('type', 'expense')->has('moneyAccounts', 1));

        $this->actingAs($finance)->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank, ['post' => true]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $entry = JournalEntry::query()->sole();
        $this->assertTrue($entry->isPosted());
        $this->actingAs($finance)->get(route('finance.transactions.show', $entry))->assertInertia(fn ($p) => $p
            ->where('entry.number', 'HOLD-2026-000001')->has('entry.lines', 2)->where('can.reverse', true)->where('can.edit', false));
        $this->actingAs($finance)->get(route('finance.transactions.index'))->assertInertia(fn ($p) => $p->has('entries.data', 1));
    }

    public function test_reversed_pairs_are_hidden_from_the_list_unless_asked_for(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $finance = $this->userWithRole(SystemRole::Finance);
        $this->actingAs($finance)->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank, ['post' => true]));
        $this->actingAs($finance)->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank, ['post' => true, 'description' => 'Kept']));
        $wrong = JournalEntry::query()->where('description', 'Notion')->sole();
        $this->actingAs($finance)->post(route('finance.transactions.reverse', $wrong), ['reason' => 'Booked twice'])->assertSessionHasNoErrors();

        $this->actingAs($finance)->get(route('finance.transactions.index'))
            ->assertInertia(fn ($p) => $p->has('entries.data', 1)->where('entries.data.0.description', 'Kept'));
        $this->actingAs($finance)->get(route('finance.transactions.index', ['corrections' => 1]))
            ->assertInertia(fn ($p) => $p->has('entries.data', 3)
                ->where('entries.data', fn ($rows) => collect($rows)->where('isReversed', true)->count() === 1 && collect($rows)->where('isReversal', true)->count() === 1));
    }

    public function test_drafts_can_be_edited_posted_and_deleted_over_http(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $this->actingAs($this->userWithRole(SystemRole::Finance));

        $this->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank));
        $draft = JournalEntry::query()->sole();
        $this->assertFalse($draft->isPosted());

        $this->get(route('finance.transactions.edit', $draft))->assertInertia(fn ($p) => $p->where('entry.meta.amount', '25.50'));
        $this->put(route('finance.transactions.update', $draft), $this->expensePayload($hold, $bank, ['amount' => '30']))->assertSessionHasNoErrors();
        $this->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
        $this->assertTrue($draft->fresh()->isPosted());

        // Posted: no edit, no delete.
        $this->get(route('finance.transactions.edit', $draft))->assertStatus(409);
        $this->delete(route('finance.transactions.destroy', $draft))->assertSessionHasErrors('entry');

        $this->post(route('finance.transactions.reverse', $draft), ['date' => '2026-01-20', 'reason' => 'Wrong card'])->assertRedirect();
        $this->assertSame(2, JournalEntry::query()->where('status', 'posted')->count());

        $this->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank));
        $another = JournalEntry::query()->where('status', 'draft')->sole();
        $this->delete(route('finance.transactions.destroy', $another))->assertRedirect(route('finance.transactions.index'));
        $this->assertNull($another->fresh());
    }

    public function test_ledger_errors_come_back_as_validation_errors(): void
    {
        $hold = $this->entity();
        $usd = $this->moneyAccount($hold, 'USD');

        $this->actingAs($this->owner())->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $usd, ['post' => true]))
            ->assertSessionHasErrors('rate');
        $this->actingAs($this->owner())->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $usd, ['amount' => 'abc']))
            ->assertSessionHasErrors('amount');
    }

    public function test_permissions_are_per_entity(): void
    {
        $a = $this->entity('AAA');
        $b = $this->entity('BBB');
        $bankB = $this->moneyAccount($b);
        $manager = $this->userWithRole(SystemRole::Manager, $a);

        $this->actingAs($manager)->post(route('finance.transactions.store', 'expense'), $this->expensePayload($b, $bankB))->assertForbidden();
        $this->actingAs($manager)->get(route('finance.transactions.create', 'manual'))->assertForbidden(); // no journal_manual
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->post(route('finance.transactions.store', 'expense'), $this->expensePayload($b, $bankB))->assertForbidden();

        $this->actingAs($this->owner())->post(route('finance.transactions.store', 'expense'), $this->expensePayload($b, $bankB, ['post' => true]));
        $entry = JournalEntry::query()->sole();
        $this->actingAs($manager)->get(route('finance.transactions.show', $entry))->assertForbidden();
        $this->actingAs($manager)->get(route('finance.transactions.index'))->assertInertia(fn ($p) => $p->has('entries.data', 0));
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->post(route('finance.transactions.reverse', $entry))->assertForbidden();
    }

    public function test_intercompany_needs_access_to_both_entities(): void
    {
        $a = $this->entity('AAA');
        $b = $this->entity('BBB');
        $bankA = $this->moneyAccount($a);
        $bankB = $this->moneyAccount($b);
        $payload = [
            'from_entity_id' => $a->id, 'to_entity_id' => $b->id, 'date' => '2026-01-15',
            'from_account_id' => $bankA->id, 'to_account_id' => $bankB->id, 'amount_from' => '100', 'description' => 'Loan', 'post' => true,
        ];

        $this->actingAs($this->userWithRole(SystemRole::Manager, $a))->post(route('finance.transactions.store', 'intercompany'), $payload)->assertForbidden();

        $this->actingAs($this->owner())->post(route('finance.transactions.store', 'intercompany'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(2, JournalEntry::query()->where('status', 'posted')->count());

        // Reversing one side reverses the pair.
        $this->actingAs($this->owner())->post(route('finance.transactions.reverse', JournalEntry::query()->first()), ['reason' => 'Test']);
        $this->assertSame(4, JournalEntry::query()->where('status', 'posted')->count());
    }

    public function test_money_account_with_opening_balance(): void
    {
        $hold = $this->entity();

        $this->actingAs($this->userWithRole(SystemRole::Finance))->post(route('finance.money-accounts.store'), [
            'entity_id' => $hold->id, 'name' => 'Revolut', 'type' => 'bank', 'currency_code' => 'EUR',
            'institution' => 'Revolut', 'identifier' => 'LT00 0000', 'opening_balance' => '1500', 'opening_date' => '2026-01-01',
        ])->assertSessionHasNoErrors();

        $account = MoneyAccount::query()->sole();
        $this->assertSame('1101', $account->glAccount->code);
        $this->assertSame('EUR', $account->glAccount->currency_code);
        $this->assertSame(JournalEntry::query()->sole()->type->value, 'opening_balance');

        $this->actingAs($this->userWithRole(SystemRole::Finance))->get(route('finance.money-accounts.index'))
            ->assertInertia(fn ($p) => $p->where('accounts.0.balance.native', '1500'));

        // Personal accounts need a person.
        $this->actingAs($this->owner())->post(route('finance.money-accounts.store'), [
            'entity_id' => $hold->id, 'name' => 'Founder', 'type' => 'personal', 'currency_code' => 'EUR',
        ])->assertSessionHasErrors('person_id');
    }

    public function test_attachments_are_private_and_stay_on_posted_entries(): void
    {
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $this->actingAs($this->owner())->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank));
        $entry = JournalEntry::query()->sole();

        $this->post(route('finance.transactions.attachments.store', $entry), ['files' => [UploadedFile::fake()->create('receipt.pdf', 100, 'application/pdf')]])->assertSessionHasNoErrors();
        $attachment = $entry->attachments()->sole();
        $this->get(route('finance.transactions.attachments.show', [$entry, $attachment]))->assertOk()->assertDownload('receipt.pdf');
        $this->post(route('finance.transactions.attachments.store', $entry), ['files' => [UploadedFile::fake()->create('x.exe', 10)]])->assertSessionHasErrors('files.0');

        $this->post(route('finance.transactions.post', $entry));
        $this->delete(route('finance.transactions.attachments.destroy', [$entry, $attachment]))->assertSessionHasErrors('attachments');

        $outsider = User::factory()->withRole(SystemRole::Manager, $this->entity('ZZZ'))->create();
        $this->actingAs($outsider)->get(route('finance.transactions.attachments.show', [$entry, $attachment]))->assertForbidden();
    }

    public function test_period_close_and_owner_only_reopen(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $finance = $this->userWithRole(SystemRole::Finance);

        $this->actingAs($finance)->post(route('finance.periods.lock', $hold), ['month' => '2026-01'])->assertSessionHasNoErrors();
        $this->actingAs($finance)->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank, ['post' => true]))
            ->assertSessionHasErrors('date');

        $this->actingAs($finance)->post(route('finance.periods.unlock', $hold), ['month' => '2026-01'])->assertForbidden();
        $this->actingAs($this->owner())->post(route('finance.periods.unlock', $hold), ['month' => '2026-01'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('activity_log', ['event' => 'period_unlocked']);

        $this->actingAs($finance)->get(route('finance.periods.index', ['entity' => $hold->id, 'year' => 2026]))
            ->assertInertia(fn ($p) => $p->where('months.0.locked', false)->where('canUnlock', false));
    }

    public function test_exchange_rates_manual_entry_and_lookup(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Finance))->post(route('finance.exchange-rates.store'), [
            'date' => '2026-01-15', 'currency_code' => 'USD', 'per_eur' => '1.25',
        ])->assertSessionHasNoErrors();

        $this->getJson(route('finance.fx-rate', ['from' => 'USD', 'to' => 'EUR', 'date' => '2026-01-16']))->assertJsonPath('rate', '0.8');
        $this->getJson(route('finance.fx-rate', ['from' => 'GBP', 'to' => 'EUR', 'date' => '2026-01-16']))->assertJsonPath('rate', null);

        // Scoped finance users cannot change holding-wide rates.
        $this->actingAs($this->userWithRole(SystemRole::Manager, $this->entity()))->post(route('finance.exchange-rates.store'), [
            'date' => '2026-01-15', 'currency_code' => 'USD', 'per_eur' => '2',
        ])->assertForbidden();
    }

    public function test_reports_and_csv_export(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $this->actingAs($this->owner())->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank, ['post' => true, 'description' => '=HYPERLINK("x")']));

        $this->get(route('finance.reports.trial-balance', ['entity' => $hold->id, 'as_of' => '2026-01-31']))
            ->assertInertia(fn ($p) => $p->where('report.balanced', true)->has('report.rows', 2));

        $csv = $this->get(route('finance.reports.statement', ['entity' => $hold->id, 'account' => $bank->gl_account_id, 'from' => '2026-01-01', 'to' => '2026-01-31', 'format' => 'csv']));
        $csv->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $csv->streamedContent());
    }

    public function test_statement_hides_pairs_reversed_within_the_period(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $this->actingAs($this->owner())->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank, ['post' => true]));
        $this->post(route('finance.transactions.store', 'expense'), $this->expensePayload($hold, $bank, ['post' => true, 'description' => 'Kept']));
        $wrong = JournalEntry::query()->where('description', 'Notion')->sole();
        $this->post(route('finance.transactions.reverse', $wrong), ['date' => $wrong->date->toDateString(), 'reason' => 'Booked twice'])->assertSessionHasNoErrors();
        $query = ['entity' => $hold->id, 'account' => $bank->gl_account_id, 'from' => '2026-01-01', 'to' => '2026-12-31'];

        $all = $this->get(route('finance.reports.statement', [...$query, 'corrections' => 1]))->assertInertia(fn ($p) => $p->has('report.lines', 3));
        $this->get(route('finance.reports.statement', $query))
            ->assertInertia(fn ($p) => $p->has('report.lines', 1)->where('report.lines.0.description', fn ($d) => $d !== 'Notion')
                ->where('report.closing', $all->inertiaProps('report.closing')));
    }

    public function test_settings_and_counterparties(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Finance))->put(route('finance.settings.update'), ['reporting_currency' => 'USD'])->assertForbidden();

        $this->actingAs($this->owner())->put(route('finance.settings.update'), ['reporting_currency' => 'USD'])->assertSessionHasNoErrors();
        $this->assertSame('USD', Settings::reportingCurrency());

        $this->actingAs($this->userWithRole(SystemRole::Finance))->post(route('finance.counterparties.store'), ['name' => 'Figma', 'kind' => 'vendor'])->assertSessionHasNoErrors();
        $this->postJson(route('finance.counterparties.store'), ['name' => 'Figma', 'kind' => 'vendor'])->assertStatus(422);
        $this->assertSame(1, Counterparty::query()->count());
    }

    public function test_chart_of_accounts_editing_needs_manual_journal_rights(): void
    {
        $hold = $this->entity();

        $this->actingAs($this->userWithRole(SystemRole::Manager, $hold))->post(route('finance.chart.store'), [
            'entity_id' => $hold->id, 'code' => '6450', 'name' => 'AI tools', 'type' => 'expense', 'is_postable' => true,
        ])->assertForbidden();

        $this->actingAs($this->userWithRole(SystemRole::Finance))->post(route('finance.chart.store'), [
            'entity_id' => $hold->id, 'code' => '6450', 'name' => 'AI tools', 'type' => 'expense', 'is_postable' => true,
            'parent_id' => $this->account($hold, '6000')->id,
        ])->assertSessionHasNoErrors();

        // System accounts cannot be deactivated.
        $fx = $this->account($hold, '7100');
        $this->put(route('finance.chart.update', $fx), ['name' => 'FX', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertTrue($fx->fresh()->is_active);
        $this->assertSame('FX', $fx->fresh()->name);
    }
}
