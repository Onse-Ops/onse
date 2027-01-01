<?php

namespace App\Modules;

use App\Enums\Permission;

/**
 * The parts of the app an owner can turn off for the whole instance
 * (product/modules.md). Everything else is core and always on. Code-defined
 * like Permission; whether one is on is answered by Modules only.
 */
enum Module: string
{
    case Accounting = 'accounting';
    case Structure = 'structure';
    case Employment = 'employment';
    case Payroll = 'payroll';
    case Agreements = 'agreements';
    case Compliance = 'compliance';
    case Equity = 'equity';
    case Budgets = 'budgets';
    case Commitments = 'commitments';
    case Invoicing = 'invoicing';
    case Crypto = 'crypto';

    public function label(): string
    {
        return match ($this) {
            self::Accounting => __('Accounting tools'),
            self::Structure => __('Ownership and officers'),
            self::Employment => __('Employment, pay and time off'),
            self::Payroll => __('Payroll'),
            self::Agreements => __('Agreements and e-signature'),
            self::Compliance => __('Compliance'),
            self::Equity => __('Equity'),
            self::Budgets => __('Budgets'),
            self::Commitments => __('Commitments and payments calendar'),
            self::Invoicing => __('Invoices and bills'),
            self::Crypto => __('Crypto wallets'),
        };
    }

    /** What it is for, in a sentence. */
    public function description(): string
    {
        return match ($this) {
            self::Accounting => __('For accountants: manual journals, posting rules, closing months, the trial balance, the chart of accounts and the P&L structure.'),
            self::Structure => __('Who owns each company and who runs it: shareholdings, directors, groups and the structure chart.'),
            self::Employment => __('Roles, pay, time off and the people calendar.'),
            self::Payroll => __('Monthly payroll: prepare, approve and pay.'),
            self::Agreements => __('Contracts with people and counterparties, from templates or PDFs, signed online.'),
            self::Compliance => __('Identity documents of directors and owners, and what is missing.'),
            self::Equity => __('Option plans, grants and vesting.'),
            self::Budgets => __('Plan income and costs, and compare them with what happened.'),
            self::Commitments => __('Subscriptions, rent and other repeat payments, with a calendar and reminders.'),
            self::Invoicing => __('Sales invoices, credit notes and bills, with VAT.'),
            self::Crypto => __('Follow wallets and book their transfers.'),
        };
    }

    /** What goes quiet while it is off, for the owner turning it off; empty when its screens are all there is. */
    public function stops(): string
    {
        return match ($this) {
            self::Accounting => __('The books stay complete. Closed months stay closed and manual journals can\'t be reversed until it is on again. Posting rules are kept.'),
            self::Payroll => __('No new payroll is drafted. Existing drafts are kept.'),
            self::Invoicing => __('Drafts are kept.'),
            self::Agreements => __('Nobody is reminded about agreements that expire.'),
            self::Crypto => __('Wallets stop syncing, so balances go out of date and transfers in the inbox stay unbooked. Missed transfers come in when it is on again.'),
            self::Commitments => __('Nobody is reminded about payments, expiring cards and renewals.'),
            self::Compliance => __('Nobody is reminded about expiring documents, and directors without another role lose access to their company.'),
            default => '',
        };
    }

    /**
     * Modules this one can't work without.
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::Payroll => [self::Employment],
            self::Compliance => [self::Structure],
            default => [],
        };
    }

    /**
     * Modules that can't work without this one.
     *
     * @return list<self>
     */
    public function requiredBy(): array
    {
        return array_values(array_filter(self::cases(), fn (self $m) => in_array($this, $m->requires(), true)));
    }

    /**
     * Permissions that mean nothing while this module is off. Structure,
     * commitments and invoicing have none: they use entities.* and finance.*.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return array_values(array_filter(Permission::cases(), fn (Permission $p) => $p->module() === $this));
    }

    /**
     * Balance-sheet accounts (system_key) only this module fills.
     *
     * @return list<string>
     */
    public function systemAccounts(): array
    {
        return match ($this) {
            self::Payroll => ['salaries_payable'],
            self::Invoicing => ['accounts_receivable', 'accounts_payable', 'vat_recoverable', 'vat_payable'],
            default => [],
        };
    }

    /** What an instance gets until its owner chooses. */
    public function onByDefault(): bool
    {
        return in_array($this, Edition::current()->defaultModules(), true);
    }
}
