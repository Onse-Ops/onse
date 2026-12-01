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
#[Instructions('Operations panel of a holding: entities, books, wallets, people, payroll and P&L. Every tool acts as the token\'s user with their permissions. Amounts are decimal strings with a dot. Recording a payment the user tells you about ("paid 40 EUR to Hetzner from the Wise card yesterday"): 1) find-counterparties with the name: its usually_booked shows the category, entity and money account used before, reuse them; 2) otherwise list-accounts for the account and list-chart for an expense or income category; 3) record-transactions with one item (type expense or income) as a draft, then tell the user what you booked, where, and give the link. Post only when the user asks. Ask when the entity or account is unclear rather than guessing; a personal card or own pocket is a personal money account (owed to that person). From a spreadsheet, PDF or photo (XLSX, CSV, invoice list, expense report): read it yourself, map every row to an item, call record-transactions with dry_run true, show the user a short summary (count, total per currency, rows with errors and why), fix and run again without dry_run. Payments already booked are reported as duplicates, so sending a file twice is safe; mark a real repeat with allow_duplicate. Rows without a clear category: ask, or book to the closest category and say so. Bank statements belong in import-bank-lines (the bank inbox), not record-transactions. Keep the source with attach-document when you can. Write tools create drafts unless post is true; people review drafts in the app. Everything you do is in the activity log as via AI assistant; recent-activity reads it.')]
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
