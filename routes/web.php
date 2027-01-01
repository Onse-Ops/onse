<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\Admin\DocumentTypeController;
use App\Http\Controllers\Admin\IntegrationController;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SsoGroupMappingController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\AuthentikController;
use App\Http\Controllers\Compliance\ComplianceController;
use App\Http\Controllers\Compliance\ComplianceSettingsController;
use App\Http\Controllers\CurrentEntityController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Equity\EquityController;
use App\Http\Controllers\Finance\BankImportController;
use App\Http\Controllers\Finance\BankRuleController;
use App\Http\Controllers\Finance\CategoryController;
use App\Http\Controllers\Finance\ChartOfAccountsController;
use App\Http\Controllers\Finance\CommitmentController;
use App\Http\Controllers\Finance\CounterpartyController;
use App\Http\Controllers\Finance\CounterpartyDocumentController;
use App\Http\Controllers\Finance\DraftController;
use App\Http\Controllers\Finance\ExchangeRateController;
use App\Http\Controllers\Finance\FinanceSettingsController;
use App\Http\Controllers\Finance\InvoiceController;
use App\Http\Controllers\Finance\MoneyAccountController;
use App\Http\Controllers\Finance\NetWorthController;
use App\Http\Controllers\Finance\OperationController;
use App\Http\Controllers\Finance\OverviewController;
use App\Http\Controllers\Finance\PaymentCalendarController;
use App\Http\Controllers\Finance\PaymentCardController;
use App\Http\Controllers\Finance\PeriodController;
use App\Http\Controllers\Finance\PostingRuleController;
use App\Http\Controllers\Finance\ReportController;
use App\Http\Controllers\Finance\ReversalController;
use App\Http\Controllers\Finance\RuleEntryController;
use App\Http\Controllers\Finance\TransactionController;
use App\Http\Controllers\Finance\Wallets\WalletController;
use App\Http\Controllers\Finance\Wallets\WalletInboxController;
use App\Http\Controllers\Finance\Wallets\WalletRuleController;
use App\Http\Controllers\Holding\EntityController;
use App\Http\Controllers\Holding\EntityDocumentController;
use App\Http\Controllers\Holding\EntityFieldController;
use App\Http\Controllers\Holding\EntityGroupController;
use App\Http\Controllers\Holding\EntityNoteController;
use App\Http\Controllers\Holding\OfficerController;
use App\Http\Controllers\Holding\OwnershipController;
use App\Http\Controllers\Holding\PeoplePolicyController;
use App\Http\Controllers\Holding\StructureController;
use App\Http\Controllers\Payroll\PayrollController;
use App\Http\Controllers\People\AgreementController;
use App\Http\Controllers\People\AgreementTemplateController;
use App\Http\Controllers\People\CalendarController;
use App\Http\Controllers\People\EngagementController;
use App\Http\Controllers\People\PersonController;
use App\Http\Controllers\People\PersonDocumentController;
use App\Http\Controllers\People\SigningController;
use App\Http\Controllers\People\TimeOffController;
use App\Http\Controllers\Pnl\BudgetController;
use App\Http\Controllers\Pnl\PnlController;
use App\Http\Controllers\Pnl\PnlStructureController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\SetupController;
use App\Http\Middleware\RequirePasswordIfSet;
use Illuminate\Support\Facades\Route;

// Every route belongs to a module (`module:` middleware: 404 while it is off)
// or is listed as core in ModuleRoutesTest.

Route::redirect('/', '/dashboard')->name('home');

// Signing links (no account needed): token + emailed one-time code.
// Named limiters (AppServiceProvider) so each counts on its own key.
Route::get('sign-finished', [SigningController::class, 'finished'])->name('sign.finished')->middleware('module:agreements');
Route::prefix('sign/{token}')->name('sign.')->middleware('module:agreements')->group(function () {
    Route::get('/', [SigningController::class, 'show'])->middleware('throttle:sign-view')->name('show');
    Route::get('document', [SigningController::class, 'document'])->middleware('throttle:sign-view')->name('document');
    Route::post('code', [SigningController::class, 'code'])->middleware('throttle:sign-code')->name('code');
    Route::post('/', [SigningController::class, 'sign'])->middleware('throttle:sign-submit')->name('submit');
    Route::post('decline', [SigningController::class, 'decline'])->middleware('throttle:sign-submit')->name('decline');
});

Route::middleware('guest')->group(function () {
    Route::get('auth/authentik/redirect', [AuthentikController::class, 'redirect'])->name('auth.authentik.redirect');
    Route::get('auth/authentik/callback', [AuthentikController::class, 'callback'])->name('auth.authentik.callback');
});

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    // First questions to the owner; 404 in an edition without them (Edition::setupSteps).
    Route::prefix('setup')->name('setup.')->controller(SetupController::class)->group(function () {
        Route::post('books', 'books')->name('books');
        Route::post('accounts', 'accounts')->name('accounts');
        Route::post('crypto', 'crypto')->name('crypto');
        Route::post('people', 'people')->name('people');
        Route::post('finish', 'finish')->name('finish');
        Route::get('{step?}', 'show')->name('show');
    });
    Route::put('current-entity', CurrentEntityController::class)->name('current-entity.update');

    // Holding: every action authorises per entity (view anywhere / manage per entity).
    Route::get('structure', StructureController::class)->name('holding.structure')->middleware('module:structure');
    Route::resource('entities', EntityController::class)->names('holding.entities');
    Route::prefix('entities/{entity}')->name('holding.entities.')->group(function () {
        Route::get('logo', [EntityController::class, 'logo'])->name('logo');
        Route::post('logo', [EntityController::class, 'updateLogo'])->name('logo.update');
        Route::delete('logo', [EntityController::class, 'destroyLogo'])->name('logo.destroy');
        Route::middleware('module:employment')->group(function () {
            Route::put('pays-with', [EntityController::class, 'updatePaysWith'])->name('pays-with.update');
            Route::put('people-policy', [PeoplePolicyController::class, 'update'])->name('people-policy.update');
            Route::post('holidays', [PeoplePolicyController::class, 'storeHoliday'])->name('holidays.store');
            Route::delete('holidays/{holiday}', [PeoplePolicyController::class, 'destroyHoliday'])->name('holidays.destroy');
        });
        Route::middleware('module:structure')->group(function () {
            Route::post('ownerships', [OwnershipController::class, 'store'])->name('ownerships.store');
            Route::put('ownerships/{ownership}', [OwnershipController::class, 'update'])->name('ownerships.update');
            Route::delete('ownerships/{ownership}', [OwnershipController::class, 'destroy'])->name('ownerships.destroy');
            Route::post('officers', [OfficerController::class, 'store'])->name('officers.store');
            Route::put('officers/{officer}', [OfficerController::class, 'update'])->name('officers.update');
            Route::delete('officers/{officer}', [OfficerController::class, 'destroy'])->name('officers.destroy');
        });
        Route::post('documents', [EntityDocumentController::class, 'store'])->middleware('throttle:60,1')->name('documents.store');
        Route::post('notes', [EntityNoteController::class, 'store'])->name('notes.store');
        Route::middleware('module:compliance')->group(function () {
            Route::post('compliance/requests', [ComplianceController::class, 'request'])->middleware('throttle:20,1')->name('compliance.request');
            Route::post('compliance/export', [ComplianceController::class, 'export'])->middleware('throttle:10,1')->name('compliance.export');
        });
    });
    Route::middleware('module:compliance')->group(function () {
        Route::get('settings/compliance', [ComplianceSettingsController::class, 'edit'])->name('compliance.settings.edit');
        Route::put('settings/compliance', [ComplianceSettingsController::class, 'update'])->name('compliance.settings.update');
    });
    Route::get('entity-documents/{document}', [EntityDocumentController::class, 'show'])->name('holding.entities.documents.show');
    Route::put('entity-documents/{document}', [EntityDocumentController::class, 'update'])->name('holding.entities.documents.update');
    Route::delete('entity-documents/{document}', [EntityDocumentController::class, 'destroy'])->name('holding.entities.documents.destroy');
    Route::put('entity-notes/{note}', [EntityNoteController::class, 'update'])->name('holding.entities.notes.update');
    Route::delete('entity-notes/{note}', [EntityNoteController::class, 'destroy'])->name('holding.entities.notes.destroy');
    Route::get('entity-fields', [EntityFieldController::class, 'index'])->name('holding.fields.index');
    Route::post('entity-fields', [EntityFieldController::class, 'store'])->name('holding.fields.store');
    Route::put('entity-fields/{field}', [EntityFieldController::class, 'update'])->name('holding.fields.update');
    Route::put('entity-fields/{field}/move', [EntityFieldController::class, 'move'])->name('holding.fields.move');
    Route::delete('entity-fields/{field}', [EntityFieldController::class, 'destroy'])->name('holding.fields.destroy');
    Route::middleware('can:settings.manage')->group(function () {
        Route::get('settings/modules', [ModuleController::class, 'index'])->name('modules.index');
        Route::put('settings/modules/{module}', [ModuleController::class, 'update'])->name('modules.update');
        Route::get('settings/document-types', [DocumentTypeController::class, 'index'])->name('document-types.index');
        Route::post('settings/document-types', [DocumentTypeController::class, 'store'])->name('document-types.store');
        Route::put('settings/document-types/{type}', [DocumentTypeController::class, 'update'])->name('document-types.update');
        Route::put('settings/document-types/{type}/archive', [DocumentTypeController::class, 'archive'])->name('document-types.archive');
        Route::delete('settings/document-types/{type}', [DocumentTypeController::class, 'destroy'])->name('document-types.destroy');
    });
    Route::middleware('module:structure')->group(function () {
        Route::get('entity-groups', [EntityGroupController::class, 'index'])->name('holding.groups.index');
        Route::post('entity-groups', [EntityGroupController::class, 'store'])->name('holding.groups.store');
        Route::put('entity-groups/{group}', [EntityGroupController::class, 'update'])->name('holding.groups.update');
        Route::delete('entity-groups/{group}', [EntityGroupController::class, 'destroy'])->name('holding.groups.destroy');
    });

    // Finance (Phase 2). Every action authorises per entity.
    Route::prefix('finance')->name('finance.')->group(function () {
        Route::get('transactions', [TransactionController::class, 'index'])->name('transactions.index');
        Route::get('transactions/new/{type}', [OperationController::class, 'create'])->name('transactions.create');
        Route::post('transactions/new/{type}', [OperationController::class, 'store'])->name('transactions.store');
        Route::middleware('module:invoicing')->group(function () {
            Route::get('bills', [InvoiceController::class, 'index'])->name('bills.index')->defaults('kind', 'purchase');
            Route::get('invoices/settings', [InvoiceController::class, 'settings'])->name('invoices.settings');
            Route::put('invoices/settings/{entity}', [InvoiceController::class, 'updateSettings'])->name('invoices.settings.update');
            Route::post('invoices/settings/{entity}/tax-rates', [InvoiceController::class, 'storeTaxRate'])->name('invoices.tax-rates.store');
            Route::post('invoices/settings/{entity}/presets', [InvoiceController::class, 'installPresets'])->name('invoices.tax-rates.presets');
            Route::put('invoices/tax-rates/{taxRate}', [InvoiceController::class, 'updateTaxRate'])->name('invoices.tax-rates.update');
            Route::resource('invoices', InvoiceController::class);
            Route::post('invoices/{invoice}/issue', [InvoiceController::class, 'issue'])->name('invoices.issue');
            Route::post('invoices/{invoice}/pay', [InvoiceController::class, 'pay'])->name('invoices.pay');
            Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->name('invoices.cancel');
            Route::post('invoices/{invoice}/send', [InvoiceController::class, 'send'])->name('invoices.send');
            Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf'])->name('invoices.pdf');
        });
        Route::get('drafts', [DraftController::class, 'index'])->name('drafts.index');
        Route::post('drafts/bulk', [DraftController::class, 'bulk'])->name('drafts.bulk');
        Route::get('reversals', [ReversalController::class, 'index'])->name('reversals.index');
        Route::get('bank-inbox', [BankImportController::class, 'index'])->name('bank-inbox.index');
        Route::post('bank-inbox', [BankImportController::class, 'store'])->name('bank-inbox.store');
        Route::post('bank-inbox/book', [BankImportController::class, 'bookMany'])->name('bank-inbox.book-many');
        Route::get('bank-inbox/rules', [BankRuleController::class, 'index'])->name('bank-rules.index');
        Route::post('bank-inbox/rules', [BankRuleController::class, 'store'])->name('bank-rules.store');
        Route::put('bank-inbox/rules/{rule}', [BankRuleController::class, 'update'])->name('bank-rules.update');
        Route::delete('bank-inbox/rules/{rule}', [BankRuleController::class, 'destroy'])->name('bank-rules.destroy');
        Route::post('bank-inbox/{row}/book', [BankImportController::class, 'book'])->name('bank-inbox.book');
        Route::post('bank-inbox/{row}/link', [BankImportController::class, 'link'])->name('bank-inbox.link');
        Route::post('bank-inbox/{row}/ignore', [BankImportController::class, 'ignore'])->name('bank-inbox.ignore');
        Route::post('bank-inbox/{row}/reopen', [BankImportController::class, 'reopen'])->name('bank-inbox.reopen');
        Route::middleware('module:commitments')->group(function () {
            Route::get('payments', [PaymentCalendarController::class, 'index'])->name('payments.index');
            Route::get('payments/waiting', [PaymentCalendarController::class, 'waiting'])->name('payments.waiting');
            Route::put('payments/{payment}/paid', [PaymentCalendarController::class, 'paid'])->name('payments.paid');
            Route::put('payments/{payment}/match', [PaymentCalendarController::class, 'match'])->name('payments.match');
            Route::put('payments/{payment}/skip', [PaymentCalendarController::class, 'skip'])->name('payments.skip');
            Route::put('payments/{payment}/reopen', [PaymentCalendarController::class, 'reopen'])->name('payments.reopen');
            Route::resource('commitments', CommitmentController::class)->except(['show']);
            // Commitments used to be recurring templates.
            Route::redirect('recurring', '/finance/commitments');
        });
        Route::middleware('module:accounting')->group(function () {
            // Posting rules: the rules themselves, then recording by one.
            Route::post('rules/preview', [PostingRuleController::class, 'preview'])->name('rules.preview');
            Route::resource('rules', PostingRuleController::class)->except(['show'])->parameters(['rules' => 'rule']);
            Route::get('rules/{rule}/record', [RuleEntryController::class, 'create'])->name('rules.entries.create');
            Route::post('rules/{rule}/record', [RuleEntryController::class, 'store'])->middleware('throttle:60,1')->name('rules.entries.store');
            Route::post('rules/{rule}/preview', [RuleEntryController::class, 'preview'])->name('rules.entries.preview');
            Route::get('transactions/{entry}/rule', [RuleEntryController::class, 'edit'])->name('rules.entries.edit');
            Route::put('transactions/{entry}/rule', [RuleEntryController::class, 'update'])->name('rules.entries.update');
        });
        Route::middleware('module:commitments')->group(function () {
            Route::get('cards', [PaymentCardController::class, 'index'])->name('cards.index');
            Route::post('cards', [PaymentCardController::class, 'store'])->name('cards.store');
            Route::put('cards/{card}', [PaymentCardController::class, 'update'])->name('cards.update');
            Route::put('cards/{card}/archive', [PaymentCardController::class, 'archive'])->name('cards.archive');
            Route::delete('cards/{card}', [PaymentCardController::class, 'destroy'])->name('cards.destroy');
        });
        Route::get('transactions/{entry}', [TransactionController::class, 'show'])->name('transactions.show');
        Route::get('transactions/{entry}/edit', [OperationController::class, 'edit'])->name('transactions.edit');
        Route::put('transactions/{entry}', [OperationController::class, 'update'])->name('transactions.update');
        Route::delete('transactions/{entry}', [TransactionController::class, 'destroy'])->name('transactions.destroy');
        Route::post('transactions/{entry}/post', [TransactionController::class, 'post'])->name('transactions.post');
        Route::post('transactions/{entry}/reverse', [TransactionController::class, 'reverse'])->name('transactions.reverse');
        Route::put('transactions/{entry}/description', [TransactionController::class, 'describe'])->name('transactions.description');
        Route::post('transactions/{entry}/attachments', [TransactionController::class, 'storeAttachment'])->name('transactions.attachments.store');
        Route::get('transactions/{entry}/attachments/{attachment}', [TransactionController::class, 'attachment'])->name('transactions.attachments.show');
        Route::delete('transactions/{entry}/attachments/{attachment}', [TransactionController::class, 'destroyAttachment'])->name('transactions.attachments.destroy');

        Route::resource('money-accounts', MoneyAccountController::class)->except(['show']);
        Route::post('money-accounts/{money_account}/archive', [MoneyAccountController::class, 'archive'])->name('money-accounts.archive');

        Route::middleware('module:accounting')->group(function () {
            Route::get('chart', [ChartOfAccountsController::class, 'index'])->name('chart.index');
            Route::post('chart', [ChartOfAccountsController::class, 'store'])->name('chart.store');
            Route::put('chart/{account}', [ChartOfAccountsController::class, 'update'])->name('chart.update');
        });

        Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');

        Route::get('counterparties', [CounterpartyController::class, 'index'])->name('counterparties.index');
        Route::post('counterparties', [CounterpartyController::class, 'store'])->name('counterparties.store');
        Route::put('counterparties/{counterparty}', [CounterpartyController::class, 'update'])->name('counterparties.update');
        Route::post('counterparties/{counterparty}/archive', [CounterpartyController::class, 'archive'])->name('counterparties.archive');
        Route::get('counterparties/{counterparty}', [CounterpartyController::class, 'show'])->name('counterparties.show');
        Route::post('counterparties/{counterparty}/documents', [CounterpartyDocumentController::class, 'store'])->middleware('throttle:60,1')->name('counterparties.documents.store');
        Route::get('counterparty-documents/{document}', [CounterpartyDocumentController::class, 'show'])->name('counterparties.documents.show');
        Route::put('counterparty-documents/{document}', [CounterpartyDocumentController::class, 'update'])->name('counterparties.documents.update');
        Route::delete('counterparty-documents/{document}', [CounterpartyDocumentController::class, 'destroy'])->name('counterparties.documents.destroy');

        Route::middleware('module:accounting')->group(function () {
            Route::get('reports/trial-balance', [ReportController::class, 'trialBalance'])->name('reports.trial-balance');
        });
        Route::get('reports/statement', [ReportController::class, 'statement'])->name('reports.statement');
        Route::get('reports/categories', [OverviewController::class, 'categories'])->name('reports.categories');
        Route::get('reports/funding', [OverviewController::class, 'funding'])->name('reports.funding');
        Route::get('reports/debts', [OverviewController::class, 'debts'])->name('reports.debts');
        Route::get('reports/net-worth', [NetWorthController::class, 'index'])->name('reports.net-worth');
        Route::post('reports/net-worth', [NetWorthController::class, 'store'])->name('reports.net-worth.store');
        Route::get('forecast', [OverviewController::class, 'forecast'])->name('forecast');

        Route::middleware('module:accounting')->group(function () {
            Route::get('periods', [PeriodController::class, 'index'])->name('periods.index');
            Route::post('periods/{entity}/lock', [PeriodController::class, 'lock'])->name('periods.lock');
            Route::post('periods/{entity}/unlock', [PeriodController::class, 'unlock'])->name('periods.unlock');
        });

        Route::get('exchange-rates', [ExchangeRateController::class, 'index'])->name('exchange-rates.index');
        Route::post('exchange-rates', [ExchangeRateController::class, 'store'])->name('exchange-rates.store');
        Route::post('exchange-rates/fetch', [ExchangeRateController::class, 'fetch'])->middleware('throttle:6,1')->name('exchange-rates.fetch');
        Route::post('exchange-rates/backfill', [ExchangeRateController::class, 'backfill'])->middleware('throttle:6,1')->name('exchange-rates.backfill');
        Route::get('fx-rate', [ExchangeRateController::class, 'lookup'])->name('fx-rate');

        // Crypto wallets (Phase 3).
        Route::middleware('module:crypto')->group(function () {
            Route::get('wallets/inbox', [WalletInboxController::class, 'index'])->name('wallets.inbox');
            Route::post('wallets/inbox/bulk', [WalletInboxController::class, 'bulk'])->name('wallets.inbox.bulk');
            Route::post('wallets/inbox/{transaction}/categorise', [WalletInboxController::class, 'categorise'])->name('wallets.inbox.categorise');
            Route::get('wallets/inbox/{transaction}/link-candidates', [WalletInboxController::class, 'linkCandidates'])->name('wallets.inbox.link-candidates');
            Route::post('wallets/inbox/{transaction}/reopen', [WalletInboxController::class, 'reopen'])->name('wallets.inbox.reopen');
            Route::get('wallets/rules', [WalletRuleController::class, 'index'])->name('wallets.rules.index');
            Route::post('wallets/rules', [WalletRuleController::class, 'store'])->name('wallets.rules.store');
            Route::put('wallets/rules/{rule}', [WalletRuleController::class, 'update'])->name('wallets.rules.update');
            Route::delete('wallets/rules/{rule}', [WalletRuleController::class, 'destroy'])->name('wallets.rules.destroy');
            Route::resource('wallets', WalletController::class)->except(['show', 'destroy']);
            Route::post('wallets/{wallet}/move', [WalletController::class, 'move'])->name('wallets.move');
            Route::post('wallets/{wallet}/sync', [WalletController::class, 'sync'])->middleware('throttle:10,1')->name('wallets.sync');
            Route::post('wallets/{wallet}/tokens/{token}/opening', [WalletController::class, 'bookOpening'])->name('wallets.opening');
        });

        Route::get('settings', [FinanceSettingsController::class, 'edit'])->name('settings.edit');
        Route::put('settings', [FinanceSettingsController::class, 'update'])->name('settings.update');
    });

    // People directory (Phase 1: holding-wide, global people.* permissions).
    Route::get('persons/lookup', [PersonController::class, 'lookup'])->name('persons.lookup');
    Route::resource('persons', PersonController::class);
    Route::post('persons/{person}/archive', [PersonController::class, 'archive'])->name('persons.archive');
    Route::post('persons/{person}/documents', [PersonDocumentController::class, 'store'])->middleware('throttle:30,1')->name('persons.documents.store');
    Route::get('person-documents/{document}', [PersonDocumentController::class, 'show'])->name('persons.documents.show');
    Route::post('person-documents/{document}/verify', [PersonDocumentController::class, 'verify'])->name('persons.documents.verify');
    Route::delete('person-documents/{document}', [PersonDocumentController::class, 'destroy'])->name('persons.documents.destroy');

    // People (Phase 4): engagements, pay, agreements.
    Route::middleware('module:employment')->group(function () {
        Route::post('persons/{person}/engagements', [EngagementController::class, 'store'])->name('engagements.store');
        Route::put('engagements/{engagement}', [EngagementController::class, 'update'])->name('engagements.update');
        Route::delete('engagements/{engagement}', [EngagementController::class, 'destroy'])->name('engagements.destroy');
        Route::post('engagements/{engagement}/compensations', [EngagementController::class, 'storeCompensation'])->name('compensations.store');
        Route::put('compensations/{compensation}', [EngagementController::class, 'updateCompensation'])->name('compensations.update');
        Route::delete('compensations/{compensation}', [EngagementController::class, 'destroyCompensation'])->name('compensations.destroy');
        Route::post('persons/{person}/payout', [EngagementController::class, 'decidePayout'])->name('persons.payout');

        // People calendar: time off, birthdays, holidays, company events.
        Route::get('calendar', [CalendarController::class, 'index'])->name('people.calendar');
        Route::post('calendar/events', [CalendarController::class, 'storeEvent'])->name('people.calendar.events.store');
        Route::put('calendar/events/{event}', [CalendarController::class, 'updateEvent'])->name('people.calendar.events.update');
        Route::delete('calendar/events/{event}', [CalendarController::class, 'destroyEvent'])->name('people.calendar.events.destroy');
        Route::post('time-off', [TimeOffController::class, 'store'])->middleware('throttle:30,1')->name('time-off.store');
        Route::post('time-off/{timeOff}/decide', [TimeOffController::class, 'decide'])->name('time-off.decide');
        Route::post('time-off/{timeOff}/cancel', [TimeOffController::class, 'cancel'])->name('time-off.cancel');
    });

    Route::prefix('people')->name('people.')->middleware('module:agreements')->group(function () {
        Route::get('agreement-templates', [AgreementTemplateController::class, 'index'])->name('templates.index');
        Route::post('agreement-templates', [AgreementTemplateController::class, 'store'])->name('templates.store');
        Route::put('agreement-templates/{template}', [AgreementTemplateController::class, 'update'])->name('templates.update');
        Route::resource('agreements', AgreementController::class);
        Route::post('agreements/{agreement}/send', [AgreementController::class, 'send'])->name('agreements.send');
        Route::get('agreements/{agreement}/placements', [AgreementController::class, 'placements'])->name('agreements.placements');
        Route::put('agreements/{agreement}/placements', [AgreementController::class, 'savePlacements'])->name('agreements.placements.update');
        Route::post('agreements/{agreement}/sign-now', [AgreementController::class, 'signNow'])->middleware('throttle:20,1')->name('agreements.sign-now');
        Route::post('agreements/{agreement}/record', [AgreementController::class, 'record'])->name('agreements.record');
        Route::post('agreements/{agreement}/void', [AgreementController::class, 'void'])->name('agreements.void');
        Route::post('agreements/{agreement}/signers/{signer}/remind', [AgreementController::class, 'remind'])->middleware('throttle:10,1')->name('agreements.remind');
        Route::get('agreements/{agreement}/download', [AgreementController::class, 'download'])->name('agreements.download');
        Route::get('agreements/{agreement}/preview', [AgreementController::class, 'preview'])->name('agreements.preview');
    });

    // Payroll (PRD §7.5).
    Route::prefix('payroll')->name('payroll.')->middleware('module:payroll')->controller(PayrollController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('{run}', 'show')->name('show');
        Route::delete('{run}', 'destroy')->name('destroy');
        Route::post('{run}/regenerate', 'regenerate')->name('regenerate');
        Route::post('{run}/lines', 'storeLine')->name('lines.store');
        Route::post('{run}/submit', 'submit')->name('submit');
        Route::post('{run}/return', 'returnToDraft')->name('return');
        Route::post('{run}/approve', 'approve')->name('approve');
        Route::post('{run}/reopen', 'reopen')->name('reopen');
        Route::post('{run}/recalculate', 'recalculate')->name('recalculate');
        Route::post('{run}/payments', 'pay')->name('pay');
        Route::get('{run}/candidates', 'candidates')->name('candidates');
        Route::get('{run}/pdf', 'report')->name('pdf');
        Route::put('lines/{line}', 'updateLine')->name('lines.update');
        Route::put('lines/{line}/correct', 'correctLine')->name('lines.correct');
        Route::put('lines/{line}/pay-from', 'planPayFrom')->name('lines.pay-from');
        Route::delete('lines/{line}', 'destroyLine')->name('lines.destroy');
        Route::get('lines/{line}/payslip', 'payslip')->name('lines.payslip');
        Route::post('lines/{line}/invoice', 'uploadInvoice')->name('lines.invoice.store');
        Route::get('lines/{line}/invoice', 'invoice')->name('lines.invoice.show');
        Route::post('payments/{payment}/reverse', 'reversePayment')->name('payments.reverse');
        Route::post('payments/{payment}/refunds', 'refund')->name('payments.refund');
        Route::post('refunds/{refund}/reverse', 'reverseRefund')->name('refunds.reverse');
    });

    // P&L planning & control (PRD §8).
    Route::prefix('pnl')->name('pnl.')->group(function () {
        Route::get('/', [PnlController::class, 'index'])->name('index');
        Route::get('matrix', [PnlController::class, 'matrix'])->name('matrix');
        Route::get('drill', [PnlController::class, 'drill'])->name('drill');
        Route::get('export', [PnlController::class, 'export'])->name('export');
        Route::middleware('module:accounting')->group(function () {
            Route::get('structure', [PnlStructureController::class, 'index'])->name('structure');
            Route::post('structure', [PnlStructureController::class, 'store'])->name('structure.store');
            Route::put('structure/{line}', [PnlStructureController::class, 'update'])->name('structure.update');
            Route::post('structure/{line}/move', [PnlStructureController::class, 'move'])->name('structure.move');
            Route::delete('structure/{line}', [PnlStructureController::class, 'destroy'])->name('structure.destroy');
            Route::put('accounts/{account}/line', [PnlStructureController::class, 'map'])->name('accounts.map');
        });
    });
    Route::middleware('module:budgets')->group(function () {
        Route::get('budgets', [BudgetController::class, 'index'])->name('budgets.index');
        Route::post('budgets', [BudgetController::class, 'store'])->name('budgets.store');
        Route::get('budgets/{version}', [BudgetController::class, 'show'])->name('budgets.show');
        Route::put('budgets/{version}/cells', [BudgetController::class, 'save'])->name('budgets.save');
        Route::post('budgets/{version}/apply', [BudgetController::class, 'apply'])->name('budgets.apply');
        Route::post('budgets/{version}/status', [BudgetController::class, 'transition'])->name('budgets.status');
        Route::delete('budgets/{version}', [BudgetController::class, 'destroy'])->name('budgets.destroy');
    });

    // Equity (PRD §7.6).
    Route::middleware('module:equity')->group(function () {
        Route::get('equity', [EquityController::class, 'index'])->name('equity.index');
        Route::post('equity/plans', [EquityController::class, 'storePlan'])->name('equity.plans.store');
        Route::put('equity/plans/{plan}', [EquityController::class, 'updatePlan'])->name('equity.plans.update');
        Route::post('equity/plans/{plan}/grants', [EquityController::class, 'storeGrant'])->name('equity.grants.store');
        Route::get('equity/grants/{grant}', [EquityController::class, 'showGrant'])->name('equity.grants.show');
        Route::post('equity/grants/{grant}/exercise', [EquityController::class, 'exercise'])->name('equity.grants.exercise');
        Route::post('equity/grants/{grant}/cancel', [EquityController::class, 'cancel'])->name('equity.grants.cancel');
    });

    Route::get('activity', [ActivityController::class, 'index'])->name('activity.index');

    // Employee portal.
    Route::get('me', [PortalController::class, 'show'])->name('portal');
    Route::put('me/payout', [PortalController::class, 'updatePayout'])->name('portal.payout')->middleware('module:employment');
    Route::post('me/sign/{signer}', [PortalController::class, 'sign'])->middleware(['module:agreements', 'throttle:20,1'])->name('portal.sign');
    Route::get('me/profile', [PortalController::class, 'profile'])->name('portal.profile');
    Route::put('me/profile', [PortalController::class, 'updateProfile'])->name('portal.profile.update');
    Route::post('me/profile/complete', [PortalController::class, 'completeProfile'])->name('portal.profile.complete');

    Route::prefix('admin')->name('admin.')->group(function () {
        // Replaced by the activity log (kept for old links).
        Route::redirect('audit-log', '/activity')->name('audit-log');

        Route::middleware('can:users.manage')->group(function () {
            Route::resource('users', UserController::class)->except(['show', 'destroy']);
            Route::post('users/{user}/password-link', [UserController::class, 'sendPasswordLink'])
                ->middleware('throttle:6,1')
                ->name('users.password-link');

            Route::resource('roles', RoleController::class)->except(['show']);

            Route::get('sso-mappings', [SsoGroupMappingController::class, 'index'])->name('sso-mappings.index');
            Route::post('sso-mappings', [SsoGroupMappingController::class, 'store'])->name('sso-mappings.store');
            Route::delete('sso-mappings/{ssoMapping}', [SsoGroupMappingController::class, 'destroy'])->name('sso-mappings.destroy');
        });

        // API integrations hand out finance access: global settings.manage, and
        // the creator must hold what they grant (Integrations::checked).
        Route::middleware(['can:settings.manage', RequirePasswordIfSet::class])->group(function () {
            Route::get('integrations', [IntegrationController::class, 'index'])->name('integrations.index');
            Route::post('integrations', [IntegrationController::class, 'store'])->middleware('throttle:10,1')->name('integrations.store');
            Route::put('integrations/{integration}', [IntegrationController::class, 'update'])->name('integrations.update');
            Route::post('integrations/{integration}/token', [IntegrationController::class, 'rotate'])->middleware('throttle:10,1')->name('integrations.rotate');
            Route::delete('integrations/{integration}', [IntegrationController::class, 'destroy'])->name('integrations.destroy');
        });
    });
});

require __DIR__.'/settings.php';
