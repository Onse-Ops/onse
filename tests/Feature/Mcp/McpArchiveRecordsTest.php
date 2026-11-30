<?php

namespace Tests\Feature\Mcp;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Operations\RecordCashflow;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\ArchiveRecordsTool;
use App\Mcp\Tools\FindCounterpartiesTool;
use App\Mcp\Tools\ManageTransactionsTool;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Person;
use App\Models\User;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

class McpArchiveRecordsTest extends LedgerTestCase
{
    /** @param list<array<string, mixed>> $items */
    private function archive(User $user, array $items): TestResponse
    {
        return OnseServer::actingAs($user)->tool(ArchiveRecordsTool::class, ['items' => $items]);
    }

    public function test_archives_and_restores_a_counterparty_by_name(): void
    {
        $this->entity('ALPHA');
        $figma = Counterparty::query()->create(['name' => 'Figma, Inc.', 'kind' => 'vendor']);
        $finance = $this->userWithRole(SystemRole::Finance);

        $this->archive($finance, [['kind' => 'counterparty', 'name' => 'figma, inc.']])->assertSee('"archived":true');
        $archivedAt = $figma->fresh()?->archived_at;
        $this->assertNotNull($archivedAt);
        OnseServer::actingAs($finance)->tool(FindCounterpartiesTool::class, ['search' => 'Figma'])->assertDontSee('Figma, Inc.');

        // Archiving again keeps the original date; restoring brings it back.
        $this->travel(1)->days();
        $this->archive($finance, [['kind' => 'counterparty', 'id' => $figma->id]])->assertSee('"ok":1');
        $this->assertEquals($archivedAt, $figma->fresh()?->archived_at);
        $this->archive($finance, [['kind' => 'counterparty', 'name' => 'Figma, Inc.', 'archived' => false]])->assertSee('"archived":false');
        $this->assertNull($figma->fresh()?->archived_at);

        $this->archive($finance, [['kind' => 'counterparty', 'name' => 'Nobody']])->assertSee('No counterparty');
    }

    public function test_counterparties_need_finance_post_somewhere(): void
    {
        $figma = Counterparty::query()->create(['name' => 'Figma', 'kind' => 'vendor']);

        // Same answer whether or not the name exists.
        $this->archive($this->userWithRole(SystemRole::Auditor), [['kind' => 'counterparty', 'name' => 'Figma'], ['kind' => 'counterparty', 'name' => 'Nobody']])
            ->assertSee('"failed":2')->assertSee('You do not have access')->assertDontSee('No counterparty');
        $this->assertNull($figma->fresh()?->archived_at);
    }

    public function test_money_accounts_by_entity_and_name_and_posting_to_them_is_refused(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $bank = $this->moneyAccount($a, name: 'Revolut EUR');
        $owner = $this->owner();
        $draft = app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $a->id, 'date' => '2026-11-03', 'money_account_id' => $bank->id,
            'category_id' => $this->account($a, '6400')->id, 'amount' => '10', 'description' => 'Figma',
        ], $owner, false);

        $this->archive($this->userWithRole(SystemRole::Manager, $b), [['kind' => 'money_account', 'id' => $bank->id]])->assertSee('You do not have access');
        $this->assertNull($bank->fresh()?->archived_at);

        $manager = $this->userWithRole(SystemRole::Manager, $a);
        $this->archive($manager, [['kind' => 'money_account', 'entity' => 'ALPHA', 'name' => 'Revolut EUR']])->assertSee('"archived":true');
        $this->assertNotNull($bank->fresh()?->archived_at);

        // The ledger refuses posting to an archived account; restore it first.
        OnseServer::actingAs($owner)->tool(ManageTransactionsTool::class, ['items' => [['entry' => $draft->id, 'action' => 'post']]])->assertSee('archived money account');
        $this->archive($manager, [['kind' => 'money_account', 'id' => $bank->id, 'archived' => false]])->assertSee('"archived":false');
        OnseServer::actingAs($owner)->tool(ManageTransactionsTool::class, ['items' => [['entry' => $draft->id, 'action' => 'post']]])->assertSee('"ok":1');
    }

    public function test_people_need_people_manage_through_a_connection(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $jane = Person::factory()->create(['legal_name' => 'Jane Doe', 'email' => 'jane@example.com']);
        Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);

        $this->archive($this->userWithRole(SystemRole::Hr, $b), [['kind' => 'person', 'id' => $jane->id]])->assertSee('You do not have access');
        $this->archive($this->userWithRole(SystemRole::Auditor, $a), [['kind' => 'person', 'id' => $jane->id]])->assertSee('You do not have access');
        $this->assertNull($jane->fresh()?->archived_at);

        $hr = $this->userWithRole(SystemRole::Hr, $a);
        $this->archive($hr, [['kind' => 'person', 'name' => 'jane@example.com']])->assertSee('"archived":true');
        $this->assertNotNull($jane->fresh()?->archived_at);
        $this->archive($hr, [['kind' => 'person', 'id' => $jane->id, 'archived' => false]])->assertSee('"archived":false');
        $this->assertNull($jane->fresh()?->archived_at);
    }

    public function test_a_missing_name_never_matches_a_blank_preferred_name_or_identifier(): void
    {
        // MCP input is raw JSON: "" is stored as is, not turned into null.
        $a = $this->entity('ALPHA');
        $jane = Person::factory()->create(['legal_name' => 'Jane Doe', 'preferred_name' => '', 'email' => 'jane@example.com']);
        Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $bank = $this->moneyAccount($a, name: 'Revolut EUR');
        $bank->forceFill(['identifier' => ''])->save();

        $this->archive($this->owner(), [['kind' => 'person'], ['kind' => 'person', 'name' => '  '], ['kind' => 'money_account', 'entity' => 'ALPHA']])
            ->assertSee('"failed":3')->assertSee('Name the person')->assertSee('Name the account');
        $this->assertNull($jane->fresh()?->archived_at);
        $this->assertNull($bank->fresh()?->archived_at);
    }
}
