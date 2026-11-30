<?php

namespace Tests\Feature\Mcp;

use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\AddEngagementsTool;
use App\Mcp\Tools\AddEquityGrantsTool;
use App\Mcp\Tools\AddOfficersTool;
use App\Mcp\Tools\AddShareholdingsTool;
use App\Mcp\Tools\AttachDocumentTool;
use App\Mcp\Tools\CreateEntitiesTool;
use App\Mcp\Tools\CreateMoneyAccountsTool;
use App\Mcp\Tools\DraftAgreementsTool;
use App\Mcp\Tools\FindPeopleTool;
use App\Mcp\Tools\ImportBankLinesTool;
use App\Mcp\Tools\ListAccountsTool;
use App\Mcp\Tools\ListChartTool;
use App\Mcp\Tools\RecordJournalsTool;
use App\Mcp\Tools\RecordTransactionsTool;
use App\Mcp\Tools\ReferenceDataTool;
use App\Mcp\Tools\SetBudgetTool;
use App\Mcp\Tools\SetExchangeRatesTool;
use App\Mcp\Tools\SetPayTool;
use App\Mcp\Tools\UpsertCounterpartiesTool;
use App\Mcp\Tools\UpsertPeopleTool;
use App\Models\Agreement;
use App\Models\BankImportRow;
use App\Models\BudgetAmount;
use App\Models\Compensation;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\EquityGrant;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\Person;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Finance\LedgerTestCase;

class McpImportToolsTest extends LedgerTestCase
{
    public function test_lookups_are_scoped_to_the_user(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $this->moneyAccount($a, name: 'Alpha bank');
        $this->moneyAccount($b, name: 'Beta bank');
        $manager = $this->userWithRole(SystemRole::Manager, $a);

        OnseServer::actingAs($manager)->tool(ListAccountsTool::class)->assertSee('Alpha bank')->assertDontSee('Beta bank');
        OnseServer::actingAs($manager)->tool(ListChartTool::class, ['entity' => 'ALPHA'])->assertSee('6400');
        OnseServer::actingAs($manager)->tool(ListChartTool::class, ['entity' => 'BETA'])->assertSee('No entity');
        OnseServer::actingAs($manager)->tool(ReferenceDataTool::class)->assertSee('pnl_lines')->assertSee('EUR');
    }

    public function test_dry_run_reports_per_item_and_saves_nothing(): void
    {
        $a = $this->entity('ALPHA');
        $bank = $this->moneyAccount($a, name: 'Revolut EUR');
        $finance = $this->userWithRole(SystemRole::Finance);
        $items = [
            ['type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-03', 'description' => 'Figma', 'amount' => '45.00', 'account' => 'Revolut EUR', 'category' => '6400', 'counterparty' => 'Figma'],
            ['type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-04', 'description' => 'Bad', 'amount' => '10', 'account' => 'Revolut EUR', 'category' => '9999'],
            ['type' => 'income', 'entity' => 'ALPHA', 'date' => '2026-11-05', 'description' => 'Client', 'amount' => '1000', 'account' => (string) $bank->id, 'category' => '4200'],
        ];

        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => $items, 'dry_run' => true, 'create_missing_counterparties' => true])
            ->assertSee('"failed":1')->assertSee('No expense category');
        $this->assertSame(0, JournalEntry::query()->count());
        $this->assertSame(0, Counterparty::query()->count());

        // Atomic: one failure keeps everything out.
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => $items, 'atomic' => true, 'create_missing_counterparties' => true])->assertSee('"saved":false');
        $this->assertSame(0, JournalEntry::query()->count());

        // Default: the valid ones are saved as drafts.
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => $items, 'create_missing_counterparties' => true])->assertSee('"ok":2');
        $this->assertSame(2, JournalEntry::query()->where('status', 'draft')->count());
        $this->assertSame('Figma', Counterparty::query()->sole()->name);
    }

    public function test_transfers_and_manual_journals(): void
    {
        $a = $this->entity('ALPHA');
        $this->moneyAccount($a, name: 'Main');
        $this->moneyAccount($a, name: 'Savings');
        $owner = $this->owner();

        OnseServer::actingAs($owner)->tool(RecordTransactionsTool::class, ['post' => true, 'items' => [
            ['type' => 'transfer', 'entity' => 'ALPHA', 'date' => '2026-11-10', 'description' => 'To savings', 'amount' => '500', 'from_account' => 'Main', 'to_account' => 'Savings'],
        ]])->assertSee('posted');

        OnseServer::actingAs($owner)->tool(RecordJournalsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'date' => '2026-11-30', 'description' => 'Accrual', 'lines' => [
                ['account' => '6400', 'side' => 'debit', 'amount' => '120'],
                ['account' => '2100', 'side' => 'credit', 'amount' => '100'],
            ]],
        ]])->assertSee('"failed":1');

        OnseServer::actingAs($owner)->tool(RecordJournalsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'date' => '2026-11-30', 'description' => 'Accrual', 'lines' => [
                ['account' => '6400', 'side' => 'debit', 'amount' => '120'],
                ['account' => '2100', 'side' => 'credit', 'amount' => '120'],
            ]],
        ]])->assertSee('"ok":1');
        $this->assertSame(2, JournalEntry::query()->count());
    }

    public function test_counterparties_are_upserted_by_name(): void
    {
        Counterparty::query()->create(['name' => 'Figma', 'kind' => 'vendor', 'email' => 'old@figma.com']);
        $finance = $this->userWithRole(SystemRole::Finance);

        OnseServer::actingAs($finance)->tool(UpsertCounterpartiesTool::class, ['items' => [
            ['name' => 'figma', 'website' => 'figma.com', 'login' => 'ops@acme.com'],
            ['name' => 'Notion', 'kind' => 'vendor', 'country' => 'us'],
        ]])->assertSee('updated')->assertSee('created');

        $figma = Counterparty::query()->where('name', 'Figma')->sole();
        $this->assertSame('https://figma.com', $figma->website);
        $this->assertSame('old@figma.com', $figma->email);
        $this->assertSame('US', Counterparty::query()->where('name', 'Notion')->sole()->country);

        OnseServer::actingAs($this->userWithRole(SystemRole::Hr))->tool(UpsertCounterpartiesTool::class, ['items' => [['name' => 'X']]])->assertSee('You do not have access');
    }

    public function test_company_register_import(): void
    {
        $owner = $this->owner();
        OnseServer::actingAs($owner)->tool(CreateEntitiesTool::class, ['items' => [
            ['code' => 'hold', 'name' => 'Holding', 'country' => 'cy', 'functional_currency' => 'eur'],
            ['code' => 'tech-pt', 'name' => 'Tech PT', 'country' => 'PT'],
        ]])->assertSee('"ok":2');
        $this->assertTrue(Entity::query()->where('code', 'TECH-PT')->exists());

        OnseServer::actingAs($owner)->tool(UpsertPeopleTool::class, ['items' => [
            ['legal_name' => 'Jane Doe', 'email' => 'Jane@Acme.com', 'tax_id' => 'PT123'],
        ]])->assertSee('created');
        $this->assertSame('PT123', Person::query()->sole()->tax_id);

        OnseServer::actingAs($owner)->tool(AddShareholdingsTool::class, ['items' => [
            ['entity' => 'TECH-PT', 'owner_entity' => 'HOLD', 'percentage' => 80, 'effective_from' => '2026-01-01'],
            ['entity' => 'TECH-PT', 'owner_person' => 'jane@acme.com', 'percentage' => 30, 'effective_from' => '2026-01-01'],
            ['entity' => 'HOLD', 'owner_entity' => 'TECH-PT', 'percentage' => 10, 'effective_from' => '2026-01-01'],
        ]])->assertSee('"ok":1')->assertSee('100%')->assertSee('circular');
        $this->assertSame(1, EntityOwnership::query()->count());

        OnseServer::actingAs($owner)->tool(AddOfficersTool::class, ['items' => [
            ['entity' => 'TECH-PT', 'person' => 'Jane Doe', 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01'],
        ]])->assertSee('"ok":1');
        $this->assertTrue(EntityOfficer::query()->sole()->can_sign);

        // A manager cannot create entities.
        OnseServer::actingAs($this->userWithRole(SystemRole::Manager, Entity::query()->first()))
            ->tool(CreateEntitiesTool::class, ['items' => [['code' => 'X', 'name' => 'X']]])->assertSee('You do not have access');
    }

    public function test_hr_roster_import_with_pay_changes(): void
    {
        $a = $this->entity('ALPHA');
        $owner = $this->owner();

        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'person_name' => 'Ann Smith', 'person_email' => 'ann@acme.com', 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-02-01',
                'pay' => ['amount' => '4000', 'currency' => 'eur']],
        ]])->assertSee('"person_created":true');
        $engagement = Engagement::query()->sole();
        $this->assertSame('2026-02-01', Compensation::query()->sole()->effective_from->toDateString());

        // Overlap without end_current is refused; with it the old pay is closed.
        OnseServer::actingAs($owner)->tool(SetPayTool::class, ['items' => [
            ['entity' => 'ALPHA', 'person' => 'ann@acme.com', 'amount' => '4500', 'currency' => 'EUR', 'effective_from' => '2026-09-01'],
        ]])->assertSee('overlaps');
        OnseServer::actingAs($owner)->tool(SetPayTool::class, ['items' => [
            ['entity' => 'ALPHA', 'person' => 'ann@acme.com', 'amount' => '4500', 'currency' => 'EUR', 'effective_from' => '2026-09-01', 'end_current' => true],
        ]])->assertSee('"ok":1');
        $this->assertSame('2026-08-31', $engagement->compensations()->reorder()->orderBy('effective_from')->first()->effective_to->toDateString());

        OnseServer::actingAs($owner)->tool(FindPeopleTool::class, ['search' => 'ann'])->assertSee('Ann Smith')->assertSee('Engineer');
        $this->assertNotNull($a);
    }

    public function test_bank_accounts_statement_lines_and_rates(): void
    {
        $this->entity('ALPHA');
        $this->rate('USD', '0.92', '2026-01-01');
        $finance = $this->userWithRole(SystemRole::Finance);

        OnseServer::actingAs($finance)->tool(CreateMoneyAccountsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'name' => 'Wise USD', 'currency' => 'usd', 'identifier' => 'GB00WISE1', 'opening_balance' => '2500', 'opening_date' => '2026-01-01'],
        ]])->assertSee('opening_entry_id');
        $account = MoneyAccount::query()->where('name', 'Wise USD')->sole();
        $this->assertSame('USD', $account->currency_code);

        $lines = [
            ['date' => '2026-11-02', 'amount' => '-49.00', 'description' => 'NOTION', 'reference' => 'R1'],
            ['date' => '2026-11-03', 'amount' => '1200', 'description' => 'Client', 'reference' => 'R2'],
        ];
        OnseServer::actingAs($finance)->tool(ImportBankLinesTool::class, ['entity' => 'ALPHA', 'account' => 'GB00WISE1', 'lines' => $lines, 'dry_run' => true])->assertSee('"lines":2');
        $this->assertSame(0, BankImportRow::query()->count());
        OnseServer::actingAs($finance)->tool(ImportBankLinesTool::class, ['entity' => 'ALPHA', 'account' => 'Wise USD', 'lines' => $lines, 'source' => 'nov.pdf']);
        $this->assertSame(2, BankImportRow::query()->count());
        // Importing the same statement again flags duplicates.
        OnseServer::actingAs($finance)->tool(ImportBankLinesTool::class, ['entity' => 'ALPHA', 'account' => 'Wise USD', 'lines' => $lines])->assertSee('"possible_duplicates":2');

        OnseServer::actingAs($finance)->tool(SetExchangeRatesTool::class, ['items' => [['date' => '2026-11-03', 'currency' => 'usd', 'per_eur' => '1.08']]])->assertSee('"ok":1');
        $this->assertSame('manual', ExchangeRate::query()->where('currency_code', 'USD')->whereDate('date', '2026-11-03')->sole()->source);
        // Holding-wide rates need global finance.post.
        OnseServer::actingAs($this->userWithRole(SystemRole::Manager, Entity::query()->sole()))
            ->tool(SetExchangeRatesTool::class, ['items' => [['date' => '2026-11-03', 'currency' => 'USD', 'per_eur' => '1.1']]])->assertSee('You do not have access');
    }

    public function test_budget_equity_agreements_and_attachments(): void
    {
        Storage::fake((string) config('filesystems.documents'));
        $a = $this->entity('ALPHA');
        $owner = $this->owner();
        $jane = Person::factory()->create(['legal_name' => 'Jane Doe', 'email' => 'jane@acme.com']);
        Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);

        OnseServer::actingAs($owner)->tool(SetBudgetTool::class, ['year' => 2027, 'name' => '2027 plan', 'items' => [
            ['entity' => 'ALPHA', 'line' => 'software', 'month' => '2027-01', 'amount' => '300'],
            ['entity' => 'ALPHA', 'line' => 'software', 'month' => '2027-02', 'amount' => '300'],
            ['entity' => 'ALPHA', 'line' => 'nope', 'month' => '2027-02', 'amount' => '1'],
        ]])->assertSee('"ok":2')->assertSee('No P&L line');
        $this->assertSame(2, BudgetAmount::query()->count());

        // The first item fails after creating the version: later items still save.
        OnseServer::actingAs($owner)->tool(SetBudgetTool::class, ['year' => 2028, 'name' => '2028 plan', 'items' => [
            ['entity' => 'ALPHA', 'line' => 'software', 'month' => '2030-01', 'amount' => '1'],
            ['entity' => 'ALPHA', 'line' => 'software', 'month' => '2028-01', 'amount' => '5'],
        ]])->assertSee('"ok":1')->assertSee('outside this budget year');
        $this->assertSame(3, BudgetAmount::query()->count());

        OnseServer::actingAs($owner)->tool(AddEquityGrantsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'plan' => 'ESOP', 'pool_size' => 1000, 'person' => 'jane@acme.com', 'type' => 'options', 'quantity' => 800, 'grant_date' => '2026-01-01'],
            ['entity' => 'ALPHA', 'plan' => 'esop', 'person' => 'jane@acme.com', 'type' => 'options', 'quantity' => 300, 'grant_date' => '2026-02-01'],
        ]])->assertSee('Only 200 left');
        $this->assertSame(1, EquityGrant::query()->count());

        OnseServer::actingAs($owner)->tool(DraftAgreementsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'person' => 'Jane Doe', 'type' => 'nda', 'title' => 'NDA', 'text' => "First <b>clause</b>.\n\nSecond clause."],
        ]])->assertSee('"ok":1');
        $agreement = Agreement::query()->sole();
        $this->assertSame('draft', $agreement->status->value);
        $this->assertStringContainsString('&lt;b&gt;', (string) $agreement->body_html);
        $this->assertSame('jane@acme.com', $agreement->signers()->sole()->email);

        $entry = JournalEntry::query()->create(['entity_id' => $a->id, 'type' => 'manual', 'date' => '2026-11-01', 'description' => 'X', 'status' => 'draft', 'created_by' => $owner->id]);
        OnseServer::actingAs($owner)->tool(AttachDocumentTool::class, ['transaction_id' => $entry->id, 'file_name' => 'invoice.pdf', 'content_base64' => base64_encode('%PDF-1.4 test')])->assertSee('attachment_id');
        $this->assertSame('invoice.pdf', $entry->attachments()->sole()->original_name);
        OnseServer::actingAs($owner)->tool(AttachDocumentTool::class, ['transaction_id' => $entry->id, 'file_name' => 'run.exe', 'content_base64' => base64_encode('x')])->assertSee('Unsupported file type');
        OnseServer::actingAs($this->userWithRole(SystemRole::Hr))->tool(AttachDocumentTool::class, ['transaction_id' => $entry->id, 'file_name' => 'a.pdf', 'content_base64' => base64_encode('x')])->assertSee('You do not have access');
    }
}
