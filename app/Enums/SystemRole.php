<?php

namespace App\Enums;

/**
 * Roles seeded on install, each edition its own (App\Modules\Edition). Their permissions stay editable (except owner,
 * which implicitly holds everything); they just cannot be deleted or renamed.
 */
enum SystemRole: string
{
    case Owner = 'owner';
    case Finance = 'finance';
    case Hr = 'hr';
    case Manager = 'manager';
    case Auditor = 'auditor';
    case Compliance = 'compliance';
    case Employee = 'employee';
    case Adult = 'adult';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Finance => 'Finance',
            self::Hr => 'HR',
            self::Manager => 'Entity manager',
            self::Auditor => 'Auditor',
            self::Compliance => 'Compliance',
            self::Employee => 'Employee',
            self::Adult => 'Adult',
            self::Viewer => 'Viewer',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Full access to everything. Can only be granted globally.',
            self::Finance => 'Books, wallets, payroll payments, budgets and compliance files.',
            self::Hr => 'People, agreements and signing. No salary amounts unless granted.',
            self::Manager => 'Day-to-day finance and budgets within their entity.',
            self::Auditor => 'Read-only access to books, people and the audit log.',
            self::Compliance => 'KYC files of officers and beneficial owners, incl. source of funds.',
            self::Employee => 'Self-service portal only.',
            self::Adult => 'Sees and records money, plans budgets and keeps the papers.',
            self::Viewer => 'Sees money, budgets and papers, changes nothing.',
        };
    }

    /** @return list<Permission> */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::Owner, self::Employee => [],
            self::Finance => [
                Permission::EntitiesView,
                Permission::FinanceView, Permission::FinancePost, Permission::FinanceApprove,
                Permission::FinanceCategories, Permission::FinanceJournalManual, Permission::FinancePeriodClose,
                Permission::WalletsView, Permission::WalletsManage,
                Permission::CompensationView,
                Permission::PayrollView, Permission::PayrollPrepare, Permission::PayrollPay,
                Permission::BudgetView, Permission::BudgetEdit,
                Permission::ReportsConsolidated,
                // KYC of officers and owners, incl. source of funds.
                Permission::ComplianceView, Permission::ComplianceManage,
            ],
            self::Hr => [
                Permission::EntitiesView,
                Permission::PeopleView, Permission::PeopleManage,
                Permission::AgreementsManage,
                // No payroll: runs show every salary (needs compensation.view).
                Permission::EquityView,
            ],
            self::Manager => [
                Permission::EntitiesView,
                Permission::FinanceView, Permission::FinancePost,
                Permission::PeopleView,
                Permission::BudgetView, Permission::BudgetEdit,
            ],
            // Money documents (source of funds/wealth) stay out of HR unless
            // someone is given this role as well.
            self::Compliance => [
                Permission::EntitiesView,
                Permission::PeopleView,
                Permission::ComplianceView, Permission::ComplianceManage,
            ],
            // People, modules, settings and the activity of others stay with the owner.
            self::Adult => [
                Permission::EntitiesView, Permission::EntitiesManage,
                // Approves what the other one recorded above the limit; nobody approves their own.
                Permission::FinanceView, Permission::FinancePost, Permission::FinanceApprove, Permission::FinanceCategories,
                Permission::WalletsView, Permission::WalletsManage,
                Permission::BudgetView, Permission::BudgetEdit,
                Permission::ReportsConsolidated,
            ],
            self::Viewer => [
                Permission::EntitiesView,
                Permission::FinanceView, Permission::WalletsView,
                Permission::BudgetView,
                Permission::ReportsConsolidated,
            ],
            self::Auditor => [
                Permission::EntitiesView,
                Permission::FinanceView, Permission::WalletsView,
                Permission::PeopleView, Permission::CompensationView,
                Permission::PayrollView, Permission::EquityView,
                Permission::BudgetView,
                Permission::ReportsConsolidated, Permission::AuditView,
            ],
        };
    }
}
