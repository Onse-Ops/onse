<?php

namespace Tests\Feature\Mcp;

use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\AddOfficersTool;
use App\Mcp\Tools\AttachDocumentTool;
use App\Mcp\Tools\FindCounterpartiesTool;
use App\Mcp\Tools\FindPeopleTool;
use App\Mcp\Tools\RecordJournalsTool;
use App\Mcp\Tools\RecordTransactionsTool;
use App\Mcp\Tools\SetPayTool;
use App\Models\Compensation;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\EntityOfficer;
use App\Models\JournalEntry;
use App\Models\Person;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Finance\LedgerTestCase;

/** Regression tests from the review of the document-import tools. */
class McpImportSecurityTest extends LedgerTestCase
{
    public function test_counterparty_lookup_needs_finance_view(): void
    {
        Counterparty::query()->create(['name' => 'Vendor', 'kind' => 'vendor', 'tax_id' => 'TAX-123']);

        OnseServer::actingAs($this->userWithRole(SystemRole::Employee))->tool(FindCounterpartiesTool::class)
            ->assertSee('You do not have access')->assertDontSee('TAX-123');
        OnseServer::actingAs($this->userWithRole(SystemRole::Finance))->tool(FindCounterpartiesTool::class)->assertSee('TAX-123');
    }

    public function test_people_lookup_hides_engagements_in_other_entities(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $p = Person::factory()->create(['legal_name' => 'Jane Doe']);
        Engagement::query()->create(['person_id' => $p->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        Engagement::query()->create(['person_id' => $p->id, 'entity_id' => $b->id, 'type' => 'contractor', 'title' => 'SecretTitle', 'start_date' => '2026-01-01']);

        OnseServer::actingAs($this->userWithRole(SystemRole::Hr, $a))->tool(FindPeopleTool::class, ['search' => 'Jane'])
            ->assertSee('CTO')->assertDontSee('SecretTitle');
    }

    public function test_manual_journals_need_finance_post(): void
    {
        $a = $this->entity('ALPHA');
        $role = Role::query()->create(['name' => 'jm', 'label' => 'JM', 'is_system' => false]);
        $role->syncPermissions(['finance.journal_manual', 'finance.view']);
        $user = $this->userWithRole('jm', $a);

        OnseServer::actingAs($user)->tool(RecordJournalsTool::class, ['post' => true, 'items' => [[
            'entity' => 'ALPHA', 'date' => '2026-11-03', 'description' => 'adj',
            'lines' => [['account' => '6400', 'side' => 'debit', 'amount' => '10'], ['account' => '7100', 'side' => 'credit', 'amount' => '10']],
        ]]])->assertSee('You do not have access');
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_unexpected_errors_fail_the_item_and_never_commit_an_atomic_batch(): void
    {
        $a = $this->entity('ALPHA');
        $this->moneyAccount($a, name: 'Revolut EUR');
        $finance = $this->userWithRole(SystemRole::Finance);
        $ok = ['type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-03', 'description' => 'Figma', 'amount' => '45.00', 'account' => 'Revolut EUR', 'category' => '6400'];

        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => [$ok, [...$ok, 'amount' => ['45']]], 'atomic' => true])
            ->assertSee('"saved":false')->assertSee('"failed":1');
        $this->assertSame(0, JournalEntry::query()->count());

        // A value the database refuses fails only its own item.
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => [$ok, [...$ok, 'description' => str_repeat('x', 600)]]])
            ->assertSee('"ok":1')->assertSee('"failed":1');
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_ending_the_current_pay_is_validated_and_audited(): void
    {
        $a = $this->entity('ALPHA');
        $p = Person::factory()->create(['legal_name' => 'Jane Doe', 'email' => 'jane@acme.com']);
        Engagement::query()->create(['person_id' => $p->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $owner = $this->owner();
        $pay = fn (string $from, string $amount) => ['items' => [['entity' => 'ALPHA', 'person' => 'jane@acme.com', 'amount' => $amount, 'currency' => 'EUR', 'effective_from' => $from, 'end_current' => true]]];

        OnseServer::actingAs($owner)->tool(SetPayTool::class, $pay('2026-01-01', '1000'))->assertSee('"ok":1');
        $first = Compensation::query()->sole();
        OnseServer::actingAs($owner)->tool(SetPayTool::class, $pay('next tuesday', '2000'))->assertSee('effective_from');
        OnseServer::actingAs($owner)->tool(SetPayTool::class, $pay('2026-06-01', '2000'))->assertSee('"ok":1');

        $this->assertSame('2026-05-31', $first->fresh()->effective_to->toDateString());
        $this->assertTrue(DB::table('activity_log')->where('subject_type', $first->getMorphClass())->where('subject_id', $first->id)->where('event', 'updated')->exists());
    }

    public function test_person_names_resolve_only_among_visible_people(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $visible = Person::factory()->create(['legal_name' => 'Anna Smith']);
        $hidden = Person::factory()->create(['legal_name' => 'Anna Smith']);
        Engagement::query()->create(['person_id' => $visible->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        Engagement::query()->create(['person_id' => $hidden->id, 'entity_id' => $b->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $role = Role::query()->create(['name' => 'em', 'label' => 'EM', 'is_system' => false]);
        $role->syncPermissions(['entities.view', 'entities.manage', 'people.view']);

        OnseServer::actingAs($this->userWithRole('em', $a))->tool(AddOfficersTool::class, ['items' => [['entity' => 'ALPHA', 'person' => 'Anna Smith', 'role' => 'director', 'effective_from' => '2026-01-01']]])
            ->assertSee('"ok":1');
        $this->assertSame($visible->id, EntityOfficer::query()->sole()->person_id);
    }

    public function test_attachments_must_match_their_extension(): void
    {
        Storage::fake((string) config('filesystems.documents'));
        $a = $this->entity('ALPHA');
        $owner = $this->owner();
        $entry = JournalEntry::query()->create(['entity_id' => $a->id, 'type' => 'manual', 'date' => '2026-11-01', 'description' => 'X', 'status' => 'draft', 'created_by' => $owner->id]);

        OnseServer::actingAs($owner)->tool(AttachDocumentTool::class, ['transaction_id' => $entry->id, 'file_name' => 'invoice.pdf', 'content_base64' => base64_encode('<html><script>x</script></html>')])
            ->assertSee('does not match');
        $this->assertSame(0, $entry->attachments()->count());
    }
}
