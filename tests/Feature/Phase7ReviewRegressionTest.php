<?php

namespace Tests\Feature;

use App\Banking\CsvStatement;
use App\Enums\SystemRole;
use App\Equity\Vesting;
use App\Ledger\LedgerException;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\BalancesTool;
use App\Models\BankImportRow;
use App\Models\Commitment;
use App\Models\Engagement;
use App\Models\EquityGrant;
use App\Models\EquityPlan;
use App\Models\JournalEntry;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the Phase 7 review. */
class Phase7ReviewRegressionTest extends LedgerTestCase
{
    public function test_an_approver_cannot_post_a_draft_they_edited(): void
    {
        $entity = $this->entity();
        $entity->update(['expense_approval_threshold' => '1000']);
        $bank = $this->moneyAccount($entity);
        $clerk = $this->userWithRole(SystemRole::Finance);
        $approver = $this->userWithRole(SystemRole::Finance);
        $payload = fn (string $amount, bool $post) => ['entity_id' => $entity->id, 'date' => '2026-11-15', 'money_account_id' => $bank->id, 'category_id' => $this->account($entity, '6400')->id, 'amount' => $amount, 'description' => 'X', 'post' => $post];

        $this->actingAs($clerk)->post(route('finance.transactions.store', 'expense'), $payload('5', false));
        $draft = JournalEntry::query()->sole();
        $this->actingAs($approver)->put(route('finance.transactions.update', $draft), $payload('50000', true))->assertSessionHasNoErrors();

        $this->assertFalse($draft->fresh()->isPosted(), 'the editor cannot approve their own change');
        $this->actingAs($approver)->post(route('finance.transactions.post', $draft))->assertSessionHasErrors('post');
        $this->actingAs($this->owner())->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
    }

    public function test_manual_journals_follow_the_approval_limit(): void
    {
        $entity = $this->entity();
        $entity->update(['expense_approval_threshold' => '100']);
        $bank = $this->moneyAccount($entity);
        $finance = $this->userWithRole(SystemRole::Finance);

        $this->actingAs($finance)->post(route('finance.transactions.store', 'manual'), [
            'entity_id' => $entity->id, 'date' => '2026-11-15', 'description' => 'Big', 'post' => true,
            'lines' => [
                ['account_id' => $this->account($entity, '6600')->id, 'side' => 'debit', 'amount' => '500', 'currency' => 'EUR'],
                ['account_id' => $bank->gl_account_id, 'side' => 'credit', 'amount' => '500', 'currency' => 'EUR'],
            ],
        ]);

        $entry = JournalEntry::query()->first();
        $this->assertNotNull($entry);
        $this->assertFalse($entry->isPosted());
    }

    public function test_only_approvers_change_the_approval_limit(): void
    {
        $entity = $this->entity();
        $entity->update(['expense_approval_threshold' => '1000']);
        $role = Role::create(['name' => 'em', 'label' => 'EM']);
        $role->syncPermissions(['entities.view', 'entities.manage']);
        $manager = User::factory()->withRole($role, $entity)->create();

        $this->actingAs($manager)->put(route('holding.entities.update', $entity), [
            'code' => $entity->code, 'name' => $entity->name, 'functional_currency' => 'EUR', 'status' => 'active', 'fiscal_year_start_month' => 1, 'expense_approval_threshold' => null,
        ]);

        $this->assertSame('1000', (string) BigDecimal::of($entity->fresh()->expense_approval_threshold)->strippedOfTrailingZeros());
    }

    public function test_equity_dates_are_bounded(): void
    {
        $entity = $this->entity();
        $person = Person::factory()->create();
        Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2024-01-01']);
        $plan = EquityPlan::query()->create(['entity_id' => $entity->id, 'name' => 'ESOP', 'pool_size' => 10000]);
        $grant = $plan->grants()->create(['person_id' => $person->id, 'type' => 'options', 'quantity' => 4800, 'grant_date' => '2025-01-01', 'vesting_start' => '2025-01-01', 'cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 1]);
        $this->actingAs($this->owner());

        $this->post(route('equity.grants.exercise', $grant), ['quantity' => 4800, 'date' => '2030-01-01'])->assertSessionHasErrors('date');
        $this->post(route('equity.grants.exercise', $grant), ['quantity' => 1000, 'date' => '2026-11-01'])->assertSessionHasNoErrors();
        $this->post(route('equity.grants.cancel', $grant), ['date' => '2025-06-01'])->assertSessionHasErrors('date');
        $this->post(route('equity.grants.cancel', $grant), ['date' => '2026-11-15'])->assertSessionHasNoErrors();
        $this->assertTrue(Activity::query()->where('event', 'cancelled')->exists());
    }

    public function test_vesting_at_month_ends_and_odd_terms(): void
    {
        $v = app(Vesting::class);
        $g = new EquityGrant(['quantity' => 1200, 'vesting_start' => '2025-01-31', 'cliff_months' => 0, 'total_months' => 12, 'frequency_months' => 1]);
        $this->assertSame(100, $v->vested($g, CarbonImmutable::parse('2025-02-28')));

        $odd = new EquityGrant(['quantity' => 4800, 'vesting_start' => '2025-01-01', 'cliff_months' => 5, 'total_months' => 50, 'frequency_months' => 12]);
        $schedule = $v->schedule($odd);
        $this->assertSame('2025-06-01', $schedule[0]['date']);
        $this->assertSame(4800, end($schedule)['vested']);
        $this->assertSame('2029-03-01', end($schedule)['date']);
    }

    public function test_recurring_keeps_the_day_and_its_entity(): void
    {
        $entity = $this->entity();
        $other = $this->entity('OTHER');
        $bank = $this->moneyAccount($entity);
        $this->actingAs($this->owner());
        $this->post(route('finance.commitments.store'), ['entity_id' => $entity->id, 'type' => 'expense', 'money_account_id' => $bank->id, 'category_id' => $this->account($entity, '6500')->id, 'amount' => '1', 'description' => 'Rent', 'every_months' => 1, 'next_date' => '2026-01-31', 'payment_method' => 'transfer', 'creates_drafts' => true, 'responsible_ids' => [auth()->id()]]);
        $t = Commitment::query()->sole();

        $this->artisan('commitments:run');
        $dates = JournalEntry::query()->orderBy('date')->pluck('date')->map(fn ($d) => $d->toDateString())->all();
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], array_slice($dates, 0, 3));

        $this->put(route('finance.commitments.update', $t), ['entity_id' => $other->id, 'type' => 'expense', 'money_account_id' => $this->moneyAccount($other, name: 'B')->id, 'category_id' => $this->account($other, '6500')->id, 'amount' => '1', 'description' => 'Rent', 'every_months' => 1, 'next_date' => '2026-12-31', 'payment_method' => 'transfer', 'responsible_ids' => [auth()->id()]])
            ->assertSessionHasErrors('money_account_id');
    }

    public function test_csv_parsing_edge_cases(): void
    {
        $csv = app(CsvStatement::class);
        $map = ['delimiter' => ';', 'has_header' => false, 'date' => 0, 'date_format' => 'd.m.Y', 'amount' => 1, 'decimal' => '.'];
        $rows = $csv->parse("01.11.2026;1,234.50\n02.11.2026;(12.50)\n03.11.2026;12.50-\n", $map, 'EUR');
        $this->assertSame(['1234.5', '-12.5', '-12.5'], array_column($rows, 'amount'));

        foreach (["01.11.2026;-12,50\n", "31.02.2026;1\n"] as $bad) {
            try {
                $csv->parse($bad, $map, 'EUR');
                $this->fail("accepted {$bad}");
            } catch (LedgerException) {
                $this->addToAssertionCount(1);
            }
        }

        $cyrillic = mb_convert_encoding("01.11.2026;5;Оплата\n", 'Windows-1251', 'UTF-8');
        $this->assertSame('Оплата', $csv->parse($cyrillic, [...$map, 'description' => 2], 'EUR')[0]['description']);
    }

    public function test_identical_lines_in_one_statement_are_both_kept(): void
    {
        $entity = $this->entity();
        $bank = $this->moneyAccount($entity);
        $this->actingAs($this->owner());
        $this->post(route('finance.bank-inbox.store'), [
            'money_account_id' => $bank->id,
            'file' => UploadedFile::fake()->createWithContent('s.csv', "d;a\n01.11.2026;-3.50\n01.11.2026;-3.50\n"),
            'mapping' => ['delimiter' => ';', 'has_header' => '1', 'date' => 0, 'date_format' => 'd.m.Y', 'amount' => 1, 'decimal' => '.'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, BankImportRow::query()->where('status', 'pending')->count());
    }

    public function test_bank_inbox_drafts_are_changed_from_the_inbox(): void
    {
        $entity = $this->entity();
        $bank = $this->moneyAccount($entity);
        $this->actingAs($this->owner());
        $this->post(route('finance.bank-inbox.store'), [
            'money_account_id' => $bank->id,
            'file' => UploadedFile::fake()->createWithContent('s.csv', "d;a\n01.11.2026;-3.50\n"),
            'mapping' => ['delimiter' => ';', 'has_header' => '1', 'date' => 0, 'date_format' => 'd.m.Y', 'amount' => 1, 'decimal' => '.'],
        ]);
        $row = BankImportRow::query()->sole();
        $this->post(route('finance.bank-inbox.book', $row), ['category_id' => $this->account($entity, '6900')->id, 'post' => false])->assertSessionHasNoErrors();
        $draft = $row->fresh()->journalEntry;

        $this->delete(route('finance.transactions.destroy', $draft))->assertSessionHasErrors('entry');
        $this->assertNotNull($draft->fresh());
    }

    public function test_mcp_rejects_odd_entity_arguments(): void
    {
        $this->entity();
        OnseServer::actingAs($this->owner())->tool(BalancesTool::class, ['entity' => ['x']])->assertSee('You do not have access');
    }

    public function test_tokens_need_the_mcp_ability(): void
    {
        $user = $this->owner();
        $token = $user->createToken('other', ['something-else'])->plainTextToken;
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }
}
