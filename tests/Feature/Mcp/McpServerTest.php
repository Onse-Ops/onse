<?php

namespace Tests\Feature\Mcp;

use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\BalancesTool;
use App\Mcp\Tools\ListEmployeesTool;
use App\Mcp\Tools\PnlReportTool;
use App\Mcp\Tools\RecordExpenseTool;
use App\Models\Engagement;
use App\Models\JournalEntry;
use App\Models\Person;
use App\Models\User;
use Tests\Feature\Finance\LedgerTestCase;

class McpServerTest extends LedgerTestCase
{
    public function test_tools_respect_entity_scope(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $this->moneyAccount($a, name: 'Alpha bank');
        $this->moneyAccount($b, name: 'Beta bank');
        $manager = $this->userWithRole(SystemRole::Manager, $a);

        OnseServer::actingAs($manager)->tool(BalancesTool::class)->assertSee('Alpha bank')->assertDontSee('Beta bank');
        OnseServer::actingAs($manager)->tool(BalancesTool::class, ['entity' => 'BETA'])->assertSee('You do not have access');
        OnseServer::actingAs($manager)->tool(PnlReportTool::class, ['entity' => 'all', 'year' => 2026, 'month' => 11])->assertSee('You do not have access');
        OnseServer::actingAs($this->owner())->tool(PnlReportTool::class, ['entity' => 'all', 'year' => 2026, 'month' => 11])->assertSee('net_profit');
    }

    public function test_write_tools_create_drafts_unless_asked_to_post(): void
    {
        $a = $this->entity('ALPHA');
        $bank = $this->moneyAccount($a);
        $finance = $this->userWithRole(SystemRole::Finance);
        $args = ['entity' => 'ALPHA', 'money_account_id' => $bank->id, 'category' => '6400', 'amount' => '49.00', 'description' => 'Notion', 'date' => '2026-11-20'];

        OnseServer::actingAs($finance)->tool(RecordExpenseTool::class, $args)->assertSee('draft');
        $this->assertFalse(JournalEntry::query()->sole()->isPosted());

        OnseServer::actingAs($finance)->tool(RecordExpenseTool::class, [...$args, 'post' => true, 'allow_duplicate' => true])->assertSee('posted');
        $this->assertSame(1, JournalEntry::query()->where('status', 'posted')->count());

        // Validation errors come back as readable tool errors.
        OnseServer::actingAs($finance)->tool(RecordExpenseTool::class, [...$args, 'amount' => '1,000'])->assertSee('thousands separators');
        // No finance.post: refused.
        OnseServer::actingAs($this->userWithRole(SystemRole::Hr))->tool(RecordExpenseTool::class, $args)->assertSee('You do not have access');
    }

    public function test_employee_list_has_no_personal_identifiers(): void
    {
        $a = $this->entity('ALPHA');
        $p = Person::factory()->create(['legal_name' => 'Jane Doe', 'tax_id' => 'SECRET-123']);
        Engagement::query()->create(['person_id' => $p->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01']);

        OnseServer::actingAs($this->owner())->tool(ListEmployeesTool::class)->assertSee('Jane Doe')->assertDontSee('SECRET-123');
    }

    public function test_http_endpoint_needs_a_token_of_an_active_user(): void
    {
        $user = $this->owner();
        $token = $user->createToken('test', ['mcp'])->plainTextToken;
        $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []];

        $this->postJson('/mcp', $list)->assertUnauthorized();
        $this->postJson('/mcp', $list, ['Authorization' => "Bearer {$token}"])->assertOk()->assertSee('record-expense')->assertSee('record-transactions')->assertSee('import-bank-lines')->assertSee('dry_run');

        $call = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'balances', 'arguments' => []]];
        $user->forceFill(['is_active' => false])->save();
        $this->postJson('/mcp', $call, ['Authorization' => "Bearer {$token}"])->assertUnauthorized();
    }

    public function test_token_management(): void
    {
        $user = User::factory()->create();
        // Password confirmation is required first.
        $this->actingAs($user)->post(route('api-tokens.store'), ['name' => 'Claude', 'expires_in_days' => 30])->assertRedirect();
        $this->assertSame(0, $user->tokens()->count());
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->post(route('api-tokens.store'), ['name' => 'Claude', 'expires_in_days' => 30])->assertSessionHas('plain_token');
        $token = $user->tokens()->sole();
        $this->assertNotNull($token->expires_at);

        $other = User::factory()->create();
        $this->actingAs($other)->delete(route('api-tokens.destroy', $token->id))->assertNotFound();
        $this->actingAs($user)->delete(route('api-tokens.destroy', $token->id))->assertRedirect();
        $this->assertSame(0, $user->tokens()->count());
    }
}
