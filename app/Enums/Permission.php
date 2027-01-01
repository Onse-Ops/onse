<?php

namespace App\Enums;

use App\Modules\Module;

/**
 * The permission catalogue. Code-defined so every check is greppable and a
 * typo fails loudly; roles grant a subset of these in `role_permissions`.
 *
 * Naming: {module}.{action}. Global-only permissions are meaningful only on a
 * global role assignment — an entity-scoped assignment never grants them.
 */
enum Permission: string
{
    case EntitiesView = 'entities.view';
    case EntitiesManage = 'entities.manage';

    case FinanceView = 'finance.view';
    case FinancePost = 'finance.post';
    case FinanceApprove = 'finance.approve';
    /** Income and spending categories and their report line; the full chart needs journal_manual. */
    case FinanceCategories = 'finance.categories';
    case FinanceJournalManual = 'finance.journal_manual';
    case FinancePeriodClose = 'finance.period_close';

    case WalletsView = 'wallets.view';
    case WalletsManage = 'wallets.manage';

    case PeopleView = 'people.view';
    case PeopleManage = 'people.manage';
    case CompensationView = 'compensation.view';
    case CompensationManage = 'compensation.manage';
    case AgreementsManage = 'agreements.manage';
    case AgreementsSignAsCompany = 'agreements.sign_as_company';

    case PayrollView = 'payroll.view';
    case PayrollPrepare = 'payroll.prepare';
    case PayrollApprove = 'payroll.approve';
    case PayrollPay = 'payroll.pay';

    /** KYC files of a company's officers and beneficial owners (Compliance tab). */
    case ComplianceView = 'compliance.view';
    case ComplianceManage = 'compliance.manage';

    case EquityView = 'equity.view';
    case EquityManage = 'equity.manage';

    case BudgetView = 'budget.view';
    case BudgetEdit = 'budget.edit';
    case BudgetApprove = 'budget.approve';

    case ReportsConsolidated = 'reports.consolidated';
    case AuditView = 'audit.view';
    case UsersManage = 'users.manage';
    case SettingsManage = 'settings.manage';

    public function group(): string
    {
        return explode('.', $this->value)[0];
    }

    /** The module it belongs to (App\Modules\Module); null = core, always on. */
    public function module(): ?Module
    {
        if (in_array($this, [self::FinanceJournalManual, self::FinancePeriodClose], true)) {
            return Module::Accounting;
        }

        return match ($this->group()) {
            'compensation' => Module::Employment,
            'payroll' => Module::Payroll,
            'agreements' => Module::Agreements,
            'compliance' => Module::Compliance,
            'equity' => Module::Equity,
            'budget' => Module::Budgets,
            'wallets' => Module::Crypto,
            default => null,
        };
    }

    public function isGlobalOnly(): bool
    {
        return in_array($this, [
            self::ReportsConsolidated,
            self::AuditView,
            self::UsersManage,
            self::SettingsManage,
        ], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::EntitiesView => __('View entities'),
            self::EntitiesManage => __('Manage entities'),
            self::FinanceView => __('View finances'),
            self::FinancePost => __('Record transactions'),
            self::FinanceApprove => __('Approve transactions'),
            self::FinanceCategories => __('Manage income and spending categories'),
            self::FinanceJournalManual => __('Post manual journal entries'),
            self::FinancePeriodClose => __('Close accounting periods'),
            self::WalletsView => __('View crypto wallets'),
            self::WalletsManage => __('Manage crypto wallets'),
            self::PeopleView => __('View people'),
            self::PeopleManage => __('Manage people'),
            self::CompensationView => __('View salaries'),
            self::CompensationManage => __('Manage salaries'),
            self::AgreementsManage => __('Manage agreements'),
            self::AgreementsSignAsCompany => __('Sign agreements for the company'),
            self::PayrollView => __('View payroll'),
            self::PayrollPrepare => __('Prepare payroll'),
            self::PayrollApprove => __('Approve payroll'),
            self::PayrollPay => __('Pay payroll'),
            self::ComplianceView => __('View compliance files'),
            self::ComplianceManage => __('Manage compliance files'),
            self::EquityView => __('View equity'),
            self::EquityManage => __('Manage equity'),
            self::BudgetView => __('View budgets'),
            self::BudgetEdit => __('Edit budgets'),
            self::BudgetApprove => __('Approve budgets'),
            self::ReportsConsolidated => __('View consolidated reports'),
            self::AuditView => __('View audit log'),
            self::UsersManage => __('Manage users and roles'),
            self::SettingsManage => __('Manage settings'),
        };
    }

    public static function groupLabel(string $group): string
    {
        return match ($group) {
            'entities' => __('Entities'),
            'finance' => __('Finance'),
            'wallets' => __('Crypto wallets'),
            'people' => __('People'),
            'compensation' => __('Compensation'),
            'agreements' => __('Agreements'),
            'payroll' => __('Payroll'),
            'compliance' => __('Compliance'),
            'equity' => __('Equity'),
            'budget' => __('Budgets'),
            'reports' => __('Reports'),
            'audit' => __('Audit'),
            'users' => __('Users'),
            'settings' => __('Settings'),
            default => $group,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
