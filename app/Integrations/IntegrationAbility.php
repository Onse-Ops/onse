<?php

namespace App\Integrations;

use App\Enums\Permission;

/**
 * What an integration token may do over the REST API. Each ability maps to
 * the permissions its service user holds (in the integration's entities),
 * so the domain services run the same checks as for a person.
 */
enum IntegrationAbility: string
{
    case Read = 'read';
    case BankLines = 'bank_lines';
    case DraftTransactions = 'transactions.draft';
    case PostTransactions = 'transactions.post';
    case ExchangeRates = 'exchange_rates';

    public function label(): string
    {
        return match ($this) {
            self::Read => __('Read entities, accounts, balances, transactions and P&L'),
            self::BankLines => __('Send bank and payment lines to the bank inbox'),
            self::DraftTransactions => __('Record income and expenses as drafts'),
            self::PostTransactions => __('Record and post income and expenses'),
            self::ExchangeRates => __('Send exchange rates'),
        };
    }

    /** Exchange rates are holding-wide, so they need an all-entities scope. */
    public function needsAllEntities(): bool
    {
        return $this === self::ExchangeRates;
    }

    /** @return list<Permission> */
    public function permissions(): array
    {
        return match ($this) {
            self::Read => [Permission::EntitiesView, Permission::FinanceView, Permission::WalletsView, Permission::BudgetView, Permission::ReportsConsolidated],
            self::BankLines, self::DraftTransactions, self::PostTransactions => [Permission::EntitiesView, Permission::FinanceView, Permission::FinancePost],
            self::ExchangeRates => [Permission::FinancePost],
        };
    }
}
