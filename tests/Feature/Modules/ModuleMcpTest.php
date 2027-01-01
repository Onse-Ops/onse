<?php

namespace Tests\Feature\Modules;

use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools;
use App\Mcp\Tools\EndRecordsTool;
use App\Mcp\Tools\OnseTool;
use App\Mcp\Tools\ReferenceDataTool;
use App\Models\Engagement;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Feature\Finance\LedgerTestCase;

/** The assistant neither sees nor can call tools of a module that is off. */
class ModuleMcpTest extends LedgerTestCase
{
    /** Tools that belong to no module, or check it themselves (EndRecords, ReferenceData). */
    private const CORE = [
        Tools\BalancesTool::class, Tools\ListTransactionsTool::class, Tools\PnlReportTool::class, Tools\RecentActivityTool::class,
        Tools\RecordExpenseTool::class, Tools\RecordIncomeTool::class, Tools\RecordTransferTool::class,
        Tools\ListEntitiesTool::class, Tools\ListAccountsTool::class, Tools\ListChartTool::class,
        Tools\FindCounterpartiesTool::class, Tools\FindPeopleTool::class, ReferenceDataTool::class,
        Tools\UpsertCounterpartiesTool::class, Tools\CreateEntitiesTool::class, Tools\UpsertPeopleTool::class,
        Tools\CreateMoneyAccountsTool::class, Tools\RecordTransactionsTool::class,
        Tools\ImportBankLinesTool::class, Tools\BankInboxTool::class, Tools\BookBankLinesTool::class, Tools\SetExchangeRatesTool::class,
        Tools\AttachDocumentTool::class, Tools\ManageTransactionsTool::class, EndRecordsTool::class, Tools\ArchiveRecordsTool::class,
    ];

    private const TOOLS = [
        'accounting' => [Tools\RecordJournalsTool::class],
        'payroll' => [Tools\PayrollStatusTool::class],
        'employment' => [Tools\AddEngagementsTool::class, Tools\SetPayTool::class, Tools\ListEmployeesTool::class, Tools\PayrollStatusTool::class],
        'agreements' => [Tools\DraftAgreementsTool::class, Tools\PendingSignaturesTool::class],
        'structure' => [Tools\AddShareholdingsTool::class, Tools\AddOfficersTool::class],
        'equity' => [Tools\AddEquityGrantsTool::class],
        'budgets' => [Tools\SetBudgetTool::class],
        'crypto' => [Tools\WalletInboxTool::class, Tools\CategoriseWalletTxTool::class],
    ];

    private function off(string ...$modules): void
    {
        Settings::set(Modules::KEY, array_fill_keys($modules, false));
        $this->app->forgetScopedInstances();
    }

    /** @return list<class-string<OnseTool>> */
    private static function all(): array
    {
        return (new ReflectionClass(OnseServer::class))->getDefaultProperties()['tools'];
    }

    public function test_every_tool_belongs_to_a_module_or_is_core(): void
    {
        foreach (self::all() as $class) {
            $this->assertNotSame(in_array($class, self::CORE, true), app($class)->modules() !== [], "{$class}: declare modules(), or list it as core here (not both).");
        }
    }

    /** @return array<string, array{string, list<class-string<OnseTool>>}> */
    public static function tools(): array
    {
        $out = [];
        foreach (self::TOOLS as $module => $tools) {
            $out[$module] = [$module, $tools];
        }

        return $out;
    }

    /** @param list<class-string<OnseTool>> $tools */
    #[DataProvider('tools')]
    public function test_only_the_tools_of_a_module_go_with_it(string $module, array $tools): void
    {
        $owner = $this->owner();
        foreach ($tools as $tool) {
            $this->assertTrue(app($tool)->eligibleForRegistration());
        }

        $this->off($module);
        $gone = array_values(array_filter(self::all(), fn (string $t) => ! app($t)->eligibleForRegistration()));
        $this->assertEqualsCanonicalizing($tools, $gone);
        // Not only unlisted: a call by name is refused, for the owner too.
        foreach ($tools as $tool) {
            OnseServer::actingAs($owner)->tool($tool, [])->assertNotRegistered();
        }
    }

    public function test_ending_records_checks_the_module_of_each_kind(): void
    {
        $entity = $this->entity('ALPHA');
        $jane = Person::factory()->create();
        $job = Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $officer = EntityOfficer::query()->create(['entity_id' => $entity->id, 'person_id' => $jane->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01']);
        $items = ['items' => [
            ['kind' => 'engagement', 'id' => $job->id, 'end_date' => '2026-10-31'],
            ['kind' => 'officer', 'id' => $officer->id, 'end_date' => '2026-10-31'],
        ]];
        $owner = $this->owner();

        $this->off('employment');
        OnseServer::actingAs($owner)->tool(EndRecordsTool::class, $items)->assertSee('"ok":1')->assertSee('"failed":1');
        $this->assertNull($job->fresh()->end_date);
        $this->assertSame('2026-10-31', $officer->fresh()->effective_to?->toDateString());

        // Nothing left to end: the tool is gone.
        $this->off('employment', 'structure');
        OnseServer::actingAs($owner)->tool(EndRecordsTool::class, $items)->assertNotRegistered();
    }

    public function test_finding_people_says_nothing_of_their_work_while_employment_is_off(): void
    {
        $job = Engagement::query()->create(['person_id' => Person::factory()->create(['legal_name' => 'Jane Doe'])->id, 'entity_id' => $this->entity('ALPHA')->id, 'type' => 'employment', 'title' => 'Rocket engineer', 'start_date' => '2026-01-01']);
        $owner = $this->owner();
        OnseServer::actingAs($owner)->tool(Tools\FindPeopleTool::class, [])->assertSee('Jane Doe')->assertSee($job->title);

        $this->off('employment');
        OnseServer::actingAs($owner)->tool(Tools\FindPeopleTool::class, [])->assertSee('Jane Doe')->assertDontSee($job->title)->assertDontSee('engagements');
    }

    public function test_reference_data_leaves_out_the_lists_of_modules_that_are_off(): void
    {
        $owner = $this->owner();
        $lists = ['budget_versions', 'engagement_types', 'engagement_statuses', 'pay_periods', 'officer_roles', 'agreement_types', 'agreement_templates', 'equity_grant_types'];
        $response = OnseServer::actingAs($owner)->tool(ReferenceDataTool::class, []);
        foreach ($lists as $list) {
            $response->assertSee("\"{$list}\"");
        }

        $this->off(...array_column(Module::cases(), 'value'));
        $response = OnseServer::actingAs($owner)->tool(ReferenceDataTool::class, [])->assertSee('"currencies"')->assertSee('"transaction_types"');
        foreach ($lists as $list) {
            $response->assertDontSee("\"{$list}\"");
        }
    }
}
