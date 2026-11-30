<?php

namespace Tests\Feature\Api;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Integrations\Integrations;
use App\Ledger\Operations\RecordCashflow;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\Entity;
use App\Models\ExchangeRate;
use App\Models\Integration;
use App\Models\JournalEntry;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Finance\LedgerTestCase;

class IntegrationApiTest extends LedgerTestCase
{
    /**
     * @param  list<string>  $abilities
     * @param  list<Entity>|null  $entities
     * @return array{0: Integration, 1: string}
     */
    private function integration(array $abilities, ?array $entities = null, ?User $by = null): array
    {
        return app(Integrations::class)->create('Feed', $abilities, $entities === null ? null : array_map(fn (Entity $e) => $e->id, $entities), 30, $by ?? $this->owner());
    }

    /** @param array<string, mixed> $query */
    private function apiGet(string $token, string $route, array $query = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson(route($route, $query));
    }

    /** @param array<string, mixed> $body */
    private function apiPost(string $token, string $route, array $body): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->postJson(route($route), $body);
    }

    public function test_owner_sets_up_an_integration_and_its_token_works(): void
    {
        $e = $this->entity();
        $owner = $this->owner();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.integrations.store'), ['name' => 'Stripe', 'abilities' => ['read'], 'all_entities' => false, 'entity_ids' => [$e->id], 'expires_in_days' => 90])
            ->assertSessionHasNoErrors()->assertSessionHas('integration_token');
        $token = session('integration_token')['token'];

        $this->apiGet($token, 'api.v1.me')->assertOk()->assertJson(['name' => 'Stripe', 'abilities' => ['read'], 'entities' => ['HOLD']]);
        $this->apiGet($token, 'api.v1.entities')->assertOk()->assertJsonPath('data.0.code', 'HOLD');
    }

    public function test_the_service_user_cannot_sign_in_and_is_not_listed_as_a_user(): void
    {
        [$integration] = $this->integration(['read']);
        $user = $integration->user;
        $this->assertTrue($user->isIntegration());

        $this->post(route('login.store'), ['email' => $user->email, 'password' => ''])->assertSessionHasErrors();
        $this->assertGuest();

        $owner = $this->owner();
        $names = collect($this->actingAs($owner)->get(route('admin.users.index'))->assertOk()->inertiaProps('users.data'))->pluck('name');
        $this->assertNotContains('Feed', $names);
        $this->actingAs($owner)->get(route('admin.users.edit', $user))->assertNotFound();

        // A web session of the service user is ended at once.
        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_tokens_do_not_cross_between_the_api_and_mcp(): void
    {
        [, $token] = $this->integration(['read']);
        $person = $this->owner();
        $personal = $person->createToken('Claude', ['mcp'], now()->addDay())->plainTextToken;

        $this->apiGet($personal, 'api.v1.me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->getJson(route('api.v1.me'))->assertUnauthorized();
    }

    public function test_an_integration_sees_only_its_entities(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $this->moneyAccount($a, name: 'A bank');
        $this->moneyAccount($b, name: 'B bank');
        [, $token] = $this->integration(['read', 'bank_lines'], [$a]);

        $this->apiGet($token, 'api.v1.entities')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(['A bank'], collect($this->apiGet($token, 'api.v1.accounts')->json('data'))->pluck('name')->all());
        $this->apiGet($token, 'api.v1.accounts', ['entity' => 'BETA'])->assertUnprocessable()->assertJsonValidationErrors('entity');
        $this->apiPost($token, 'api.v1.bank-lines.store', ['entity' => 'BETA', 'account' => 'B bank', 'lines' => [['date' => '2026-11-05', 'amount' => '-5']]])
            ->assertUnprocessable();
        // Consolidated reports need all entities.
        $this->apiGet($token, 'api.v1.pnl', ['entity' => 'all', 'year' => 2026, 'month' => 11])->assertForbidden();
        $this->assertSame(0, BankImportRow::query()->count());
    }

    public function test_abilities_limit_the_endpoints(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        [, $read] = $this->integration(['read']);
        [, $drafts] = $this->integration(['transactions.draft']);
        $item = ['type' => 'expense', 'entity' => 'HOLD', 'date' => '2026-11-05', 'description' => 'Figma', 'amount' => '45', 'account' => $bank->name, 'category' => '6400'];

        $this->apiPost($read, 'api.v1.bank-lines.store', ['entity' => 'HOLD', 'account' => 'Bank', 'lines' => [['date' => '2026-11-05', 'amount' => '-5']]])->assertForbidden();
        $this->apiPost($read, 'api.v1.transactions.store', ['items' => [$item]])->assertForbidden();
        $this->apiPost($read, 'api.v1.exchange-rates.store', ['rates' => [['date' => '2026-11-05', 'currency' => 'USD', 'per_eur' => '1.08']]])->assertForbidden();
        $this->apiGet($drafts, 'api.v1.transactions.index')->assertForbidden();
        $this->apiPost($drafts, 'api.v1.transactions.store', ['mode' => 'post', 'items' => [$item]])->assertUnprocessable()->assertJsonValidationErrors('mode');
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_bank_lines_land_in_the_inbox_once_per_external_id(): void
    {
        $e = $this->entity();
        $this->moneyAccount($e, name: 'Revolut EUR');
        [$integration, $token] = $this->integration(['bank_lines'], [$e]);
        $lines = [
            ['external_id' => 'tx_1', 'date' => '2026-11-05', 'amount' => '-40.00', 'description' => 'Taxi', 'reference' => 'R1'],
            ['external_id' => 'tx_2', 'date' => '2026-11-06', 'amount' => '1200', 'description' => 'Client payment'],
            ['date' => '2026-11-06', 'amount' => '0', 'description' => 'Card check'],
        ];

        $r = $this->apiPost($token, 'api.v1.bank-lines.store', ['entity' => 'HOLD', 'account' => 'Revolut EUR', 'lines' => $lines])->assertCreated();
        $r->assertJson(['created' => 2, 'duplicates' => 0, 'skipped' => 1, 'possible_duplicates' => 0]);
        $this->assertSame(['pending', 'pending'], BankImportRow::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame($integration->user_id, BankImport::query()->sole()->created_by);

        // A resend (e.g. a retried webhook) adds nothing; a new id with the
        // same date/amount/reference is flagged as a possible duplicate.
        $again = [$lines[0], $lines[1], [...$lines[0], 'external_id' => 'tx_3'], [...$lines[0], 'external_id' => 'tx_3']];
        $r = $this->apiPost($token, 'api.v1.bank-lines.store', ['entity' => 'HOLD', 'account' => 'Revolut EUR', 'lines' => $again])->assertCreated();
        $r->assertJson(['created' => 1, 'duplicates' => 3, 'possible_duplicates' => 1]);
        $this->assertSame(3, BankImportRow::query()->count());
        $this->assertSame(['duplicate', 'duplicate', 'created', 'duplicate'], array_column($r->json('lines'), 'status'));
        $this->assertTrue($r->json('lines.2.possible_duplicate'));
    }

    public function test_transactions_as_drafts_or_posted_once_per_external_id(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        [$integration, $token] = $this->integration(['transactions.draft', 'transactions.post'], [$e]);
        $item = ['external_id' => 'inv_1', 'type' => 'income', 'entity' => 'HOLD', 'date' => '2026-11-05', 'description' => 'Invoice 1', 'amount' => '1000', 'account' => (string) $bank->id, 'category' => '4100', 'counterparty' => 'Acme'];

        // Unknown counterparty → error unless asked to add it.
        $this->apiPost($token, 'api.v1.transactions.store', ['items' => [$item]])->assertUnprocessable()->assertJsonPath('results.0.ok', false);

        $r = $this->apiPost($token, 'api.v1.transactions.store', ['create_missing_counterparties' => true, 'items' => [$item]])->assertOk();
        $r->assertJsonPath('results.0.status', 'draft')->assertJsonPath('results.0.duplicate', false);
        $draft = JournalEntry::query()->sole();
        $this->assertSame($integration->user_id, $draft->created_by);

        $r = $this->apiPost($token, 'api.v1.transactions.store', ['mode' => 'post', 'create_missing_counterparties' => true, 'items' => [$item, [...$item, 'external_id' => 'inv_2']]])->assertOk();
        $r->assertJsonPath('results.0.duplicate', true)->assertJsonPath('results.0.id', $draft->id)
            ->assertJsonPath('results.1.status', 'posted');
        $this->assertSame(2, JournalEntry::query()->count());

        // dry_run saves nothing and leaves no receipt behind.
        $this->apiPost($token, 'api.v1.transactions.store', ['dry_run' => true, 'items' => [[...$item, 'external_id' => 'inv_3']]])->assertOk()->assertJson(['saved' => false, 'ok' => 1]);
        $this->apiPost($token, 'api.v1.transactions.store', ['items' => [[...$item, 'external_id' => 'inv_3']]])->assertOk()->assertJsonPath('results.0.duplicate', false);
    }

    public function test_posting_above_the_approval_limit_leaves_a_draft(): void
    {
        $e = $this->entity();
        $e->update(['expense_approval_threshold' => '100']);
        $bank = $this->moneyAccount($e);
        $this->userWithRole(SystemRole::Finance, $e); // an approver to tell
        [, $token] = $this->integration(['transactions.post'], [$e]);
        $item = ['type' => 'expense', 'entity' => 'HOLD', 'date' => '2026-11-05', 'description' => 'Laptop', 'account' => $bank->name, 'category' => '6400'];

        $r = $this->apiPost($token, 'api.v1.transactions.store', ['mode' => 'post', 'items' => [[...$item, 'amount' => '2500'], [...$item, 'amount' => '50']]])->assertOk();
        $this->assertSame(['draft', 'posted'], array_column($r->json('results'), 'status'));
    }

    public function test_exchange_rates_need_all_entities(): void
    {
        $e = $this->entity();
        try {
            $this->integration(['exchange_rates'], [$e]);
            $this->fail('A scoped integration must not get exchange rates.');
        } catch (ValidationException $ex) {
            $this->assertArrayHasKey('abilities', $ex->errors());
        }
        [, $token] = $this->integration(['exchange_rates']);

        $r = $this->apiPost($token, 'api.v1.exchange-rates.store', ['rates' => [
            ['date' => '2026-11-05', 'currency' => 'usd', 'per_eur' => '1.08'],
            ['date' => '2026-11-05', 'currency' => 'EUR', 'per_eur' => '1'],
        ]])->assertOk();
        $r->assertJson(['ok' => 1, 'failed' => 1]);
        $this->assertSame('manual', ExchangeRate::query()->where('currency_code', 'USD')->sole()->source);
    }

    public function test_nobody_hands_out_access_they_do_not_have(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $role = Role::create(['name' => 'settings-admin', 'label' => 'Settings admin']);
        $role->syncPermissions(['settings.manage']);
        $admin = User::factory()->withRole($role)->create();
        $admin->assignRole(SystemRole::Manager, $a);

        $this->expectException(ValidationException::class);
        try {
            $this->integration(['transactions.draft'], [$a], $admin); // fine: manager of ALPHA
        } catch (ValidationException) {
            $this->fail('A manager of ALPHA may set up drafts for ALPHA.');
        }
        $this->integration(['transactions.draft'], [$a, $b], $admin);
    }

    public function test_revoking_and_rotating_stop_old_tokens(): void
    {
        $this->entity();
        $owner = $this->owner();
        [$integration, $token] = $this->integration(['read']);

        $new = app(Integrations::class)->rotate($integration, 30, $owner);
        $this->apiGet($token, 'api.v1.me')->assertUnauthorized();
        $this->apiGet($new, 'api.v1.me')->assertOk();

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.integrations.destroy', $integration))->assertSessionHasNoErrors();
        $this->apiGet($new, 'api.v1.me')->assertUnauthorized();
        $this->assertFalse($integration->user->fresh()?->is_active);
    }

    public function test_reads_balances_transactions_and_pnl(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        $owner = $this->owner();
        foreach (['2026-11-03', '2026-11-04', '2026-11-05'] as $i => $date) {
            app(RecordCashflow::class)->handle(JournalType::Income, [
                'entity_id' => $e->id, 'date' => $date, 'money_account_id' => $bank->id,
                'category_id' => $this->account($e, '4100')->id, 'amount' => (string) (100 * ($i + 1)), 'description' => "Sale {$i}",
            ], $owner, true);
        }
        [, $token] = $this->integration(['read']);

        $this->apiGet($token, 'api.v1.balances')->assertOk()->assertJsonPath('data.0.balance', '600');
        $page = $this->apiGet($token, 'api.v1.transactions.index', ['limit' => 2])->assertOk();
        $this->assertSame(['2026-11-05', '2026-11-04'], array_column($page->json('data'), 'date'));
        $next = $this->apiGet($token, 'api.v1.transactions.index', ['limit' => 2, 'cursor' => $page->json('next_cursor')])->assertOk();
        $this->assertSame(['2026-11-03'], array_column($next->json('data'), 'date'));
        $this->assertNull($next->json('next_cursor'));

        $rows = collect($this->apiGet($token, 'api.v1.pnl', ['entity' => 'HOLD', 'year' => 2026, 'month' => 11])->assertOk()->json('rows'))->keyBy('code');
        $this->assertSame('600', $rows['revenue']['actual']);
        $this->apiGet($token, 'api.v1.categories', ['entity' => 'HOLD'])->assertOk()->assertJsonFragment(['code' => '6400', 'type' => 'expense'])
            ->assertJsonFragment(['code' => '3150', 'type' => 'balance_sheet', 'account_type' => 'equity']);
    }

    public function test_a_failed_item_does_not_make_its_retry_a_duplicate(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        [, $token] = $this->integration(['transactions.draft'], [$e]);
        $item = ['external_id' => 'x1', 'type' => 'expense', 'entity' => 'HOLD', 'date' => '2026-11-05', 'description' => 'Figma', 'amount' => '45', 'account' => $bank->name];

        $r = $this->apiPost($token, 'api.v1.transactions.store', ['items' => [[...$item, 'category' => '99999'], [...$item, 'category' => '6400']]])->assertOk();
        $this->assertFalse($r->json('results.0.ok'));
        $r->assertJsonPath('results.1.duplicate', false)->assertJsonPath('results.1.status', 'draft');
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_bank_line_ids_are_unique_per_account(): void
    {
        $e = $this->entity();
        $this->moneyAccount($e, name: 'A');
        $this->moneyAccount($e, name: 'B');
        [, $token] = $this->integration(['bank_lines'], [$e]);
        $line = ['external_id' => '1', 'date' => '2026-11-05', 'amount' => '-10'];

        $this->apiPost($token, 'api.v1.bank-lines.store', ['entity' => 'HOLD', 'account' => 'A', 'lines' => [$line]])->assertCreated();
        $this->apiPost($token, 'api.v1.bank-lines.store', ['entity' => 'HOLD', 'account' => 'B', 'lines' => [$line]])->assertCreated()->assertJson(['created' => 1]);
        $this->apiPost($token, 'api.v1.bank-lines.store', ['entity' => 'HOLD', 'account' => 'B', 'lines' => [$line]])->assertOk()->assertJson(['created' => 0, 'duplicates' => 1]);
        $this->assertSame(2, BankImportRow::query()->count());
    }

    public function test_a_person_cannot_be_linked_to_an_integration_user(): void
    {
        [$integration] = $this->integration(['read']);
        $person = Person::query()->create(['legal_name' => 'Jane Doe', 'email' => 'jane@example.test']);

        $this->actingAs($this->owner())->put(route('persons.update', $person), ['legal_name' => 'Jane Doe', 'user_id' => $integration->user_id])
            ->assertSessionHasErrors('user_id');
        $this->assertNull($person->fresh()?->user_id);
    }

    public function test_a_duplicate_reveals_nothing_once_the_entity_is_out_of_scope(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $bank = $this->moneyAccount($a);
        [$integration, $token] = $this->integration(['transactions.draft'], [$a, $b]);
        $item = ['external_id' => 'x1', 'type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-05', 'description' => 'Figma', 'amount' => '45', 'account' => $bank->name, 'category' => '6400'];
        $this->apiPost($token, 'api.v1.transactions.store', ['items' => [$item]])->assertOk();

        app(Integrations::class)->update($integration, 'Feed', ['transactions.draft'], [$b->id], $this->owner());
        $this->apiPost($token, 'api.v1.transactions.store', ['items' => [[...$item, 'entity' => 'BETA']]])->assertOk()
            ->assertJsonPath('results.0.duplicate', true)->assertJsonPath('results.0.id', null)->assertJsonPath('results.0.number', null);
    }
}
