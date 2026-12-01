<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AddEngagementsTool;
use App\Mcp\Tools\AddEquityGrantsTool;
use App\Mcp\Tools\AddOfficersTool;
use App\Mcp\Tools\AddShareholdingsTool;
use App\Mcp\Tools\ArchiveRecordsTool;
use App\Mcp\Tools\AttachDocumentTool;
use App\Mcp\Tools\BalancesTool;
use App\Mcp\Tools\BankInboxTool;
use App\Mcp\Tools\BookBankLinesTool;
use App\Mcp\Tools\CategoriseWalletTxTool;
use App\Mcp\Tools\CreateEntitiesTool;
use App\Mcp\Tools\CreateMoneyAccountsTool;
use App\Mcp\Tools\DraftAgreementsTool;
use App\Mcp\Tools\EndRecordsTool;
use App\Mcp\Tools\FindCounterpartiesTool;
use App\Mcp\Tools\FindPeopleTool;
use App\Mcp\Tools\ImportBankLinesTool;
use App\Mcp\Tools\ListAccountsTool;
use App\Mcp\Tools\ListChartTool;
use App\Mcp\Tools\ListEmployeesTool;
use App\Mcp\Tools\ListEntitiesTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\ManageTransactionsTool;
use App\Mcp\Tools\PayrollStatusTool;
use App\Mcp\Tools\PendingSignaturesTool;
use App\Mcp\Tools\PnlReportTool;
use App\Mcp\Tools\RecentActivityTool;
use App\Mcp\Tools\RecordExpenseTool;
use App\Mcp\Tools\RecordIncomeTool;
use App\Mcp\Tools\RecordJournalsTool;
use App\Mcp\Tools\RecordTransactionsTool;
use App\Mcp\Tools\RecordTransferTool;
use App\Mcp\Tools\ReferenceDataTool;
use App\Mcp\Tools\SetBudgetTool;
use App\Mcp\Tools\SetExchangeRatesTool;
use App\Mcp\Tools\SetPayTool;
use App\Mcp\Tools\UpsertCounterpartiesTool;
use App\Mcp\Tools\UpsertPeopleTool;
use App\Mcp\Tools\WalletInboxTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Onse Ops')]
#[Version('1.0.0')]
#[Instructions('Operations panel of a holding: entities, books, wallets, people, payroll and P&L. Every tool acts as the token\'s user with their permissions. Amounts are decimal strings. Write tools create drafts unless post is true; people review drafts in the app. To fill the system from a document (PDF, XLSX, CSV…): read it yourself, call reference-data and the list/find tools to match names, then use the bulk tools with dry_run first, fix the reported items, and run again without dry_run. Keep the source with attach-document.')]
class OnseServer extends Server
{
    /** List every tool in one page: some clients don't follow cursors. */
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        BalancesTool::class,
        ListTransactionsTool::class,
        PnlReportTool::class,
        ListEmployeesTool::class,
        PayrollStatusTool::class,
        PendingSignaturesTool::class,
        RecentActivityTool::class,
        WalletInboxTool::class,
        RecordExpenseTool::class,
        RecordIncomeTool::class,
        RecordTransferTool::class,
        CategoriseWalletTxTool::class,
        ListEntitiesTool::class,
        ListAccountsTool::class,
        ListChartTool::class,
        FindCounterpartiesTool::class,
        FindPeopleTool::class,
        ReferenceDataTool::class,
        UpsertCounterpartiesTool::class,
        CreateEntitiesTool::class,
        UpsertPeopleTool::class,
        AddEngagementsTool::class,
        SetPayTool::class,
        AddShareholdingsTool::class,
        AddOfficersTool::class,
        CreateMoneyAccountsTool::class,
        RecordTransactionsTool::class,
        RecordJournalsTool::class,
        ImportBankLinesTool::class,
        BankInboxTool::class,
        BookBankLinesTool::class,
        SetExchangeRatesTool::class,
        SetBudgetTool::class,
        AddEquityGrantsTool::class,
        AttachDocumentTool::class,
        DraftAgreementsTool::class,
        ManageTransactionsTool::class,
        EndRecordsTool::class,
        ArchiveRecordsTool::class,
    ];
}
