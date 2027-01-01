<?php

/*
|--------------------------------------------------------------------------
| Default chart of accounts (generic, IFRS-style)
|--------------------------------------------------------------------------
|
| Installed for every entity (App\Ledger\ChartOfAccounts::ensureFor) and
| editable per entity afterwards. Headers (postable = false) only group.
| `key` marks accounts the engine looks up; never rename those keys.
| `ic` marks intercompany revenue/expense, eliminated in consolidation.
|
*/

return [
    ['code' => '1000', 'name' => 'Assets', 'type' => 'asset', 'postable' => false],
    ['code' => '1100', 'name' => 'Cash and cash equivalents', 'type' => 'asset', 'parent' => '1000', 'postable' => false, 'key' => 'cash_and_equivalents'],
    ['code' => '1200', 'name' => 'Crypto assets', 'type' => 'asset', 'parent' => '1000', 'postable' => false, 'key' => 'crypto_assets'],
    ['code' => '1300', 'name' => 'Accounts receivable', 'type' => 'asset', 'parent' => '1000', 'key' => 'accounts_receivable'],
    ['code' => '1350', 'name' => 'Owed by individuals', 'type' => 'asset', 'parent' => '1000', 'key' => 'owed_by_individuals'],
    ['code' => '1400', 'name' => 'Intercompany receivables', 'type' => 'asset', 'parent' => '1000', 'postable' => false, 'key' => 'ic_receivables'],
    ['code' => '1450', 'name' => 'VAT recoverable', 'type' => 'asset', 'parent' => '1000', 'key' => 'vat_recoverable'],
    ['code' => '1500', 'name' => 'Prepayments', 'type' => 'asset', 'parent' => '1000'],
    ['code' => '1600', 'name' => 'Loans receivable', 'type' => 'asset', 'parent' => '1000'],
    ['code' => '1800', 'name' => 'Fixed assets', 'type' => 'asset', 'parent' => '1000'],
    ['code' => '1900', 'name' => 'Other assets', 'type' => 'asset', 'parent' => '1000'],
    ['code' => '1990', 'name' => 'Suspense', 'type' => 'asset', 'parent' => '1000', 'key' => 'suspense'],

    ['code' => '2000', 'name' => 'Liabilities', 'type' => 'liability', 'postable' => false],
    ['code' => '2100', 'name' => 'Accounts payable', 'type' => 'liability', 'parent' => '2000', 'key' => 'accounts_payable'],
    ['code' => '2150', 'name' => 'Owed to individuals', 'type' => 'liability', 'parent' => '2000', 'postable' => false, 'key' => 'owed_to_individuals'],
    ['code' => '2200', 'name' => 'Salaries payable', 'type' => 'liability', 'parent' => '2000', 'key' => 'salaries_payable'],
    ['code' => '2300', 'name' => 'Taxes payable', 'type' => 'liability', 'parent' => '2000', 'key' => 'taxes_payable'],
    ['code' => '2310', 'name' => 'VAT payable', 'type' => 'liability', 'parent' => '2000', 'key' => 'vat_payable'],
    ['code' => '2400', 'name' => 'Intercompany payables', 'type' => 'liability', 'parent' => '2000', 'postable' => false, 'key' => 'ic_payables'],
    ['code' => '2500', 'name' => 'Loans payable', 'type' => 'liability', 'parent' => '2000'],
    ['code' => '2550', 'name' => 'Loans from shareholders', 'type' => 'liability', 'parent' => '2000'],
    ['code' => '2900', 'name' => 'Other liabilities', 'type' => 'liability', 'parent' => '2000'],

    ['code' => '3000', 'name' => 'Equity', 'type' => 'equity', 'postable' => false],
    ['code' => '3100', 'name' => 'Share capital', 'type' => 'equity', 'parent' => '3000'],
    ['code' => '3150', 'name' => 'Owner contributions', 'type' => 'equity', 'parent' => '3000'],
    ['code' => '3200', 'name' => 'Retained earnings', 'type' => 'equity', 'parent' => '3000', 'key' => 'retained_earnings'],
    ['code' => '3300', 'name' => 'Dividends and distributions', 'type' => 'equity', 'parent' => '3000'],
    ['code' => '3900', 'name' => 'Opening balance equity', 'type' => 'equity', 'parent' => '3000', 'key' => 'opening_balance'],

    ['code' => '4000', 'name' => 'Revenue', 'type' => 'revenue', 'postable' => false],
    ['code' => '4100', 'name' => 'Sales revenue', 'type' => 'revenue', 'parent' => '4000'],
    ['code' => '4200', 'name' => 'Service revenue', 'type' => 'revenue', 'parent' => '4000'],
    ['code' => '4800', 'name' => 'Intercompany revenue', 'type' => 'revenue', 'parent' => '4000', 'ic' => true],
    ['code' => '4900', 'name' => 'Other income', 'type' => 'revenue', 'parent' => '4000', 'key' => 'other_income'],

    ['code' => '5000', 'name' => 'Cost of sales', 'type' => 'expense', 'postable' => false],
    ['code' => '5100', 'name' => 'Cost of goods sold', 'type' => 'expense', 'parent' => '5000'],
    ['code' => '5200', 'name' => 'Direct subcontractors', 'type' => 'expense', 'parent' => '5000'],

    ['code' => '6000', 'name' => 'Operating expenses', 'type' => 'expense', 'postable' => false],
    ['code' => '6100', 'name' => 'Salaries and wages', 'type' => 'expense', 'parent' => '6000', 'key' => 'salaries_expense'],
    ['code' => '6150', 'name' => 'Contractor fees', 'type' => 'expense', 'parent' => '6000', 'key' => 'contractor_expense'],
    ['code' => '6200', 'name' => 'Employer taxes and benefits', 'type' => 'expense', 'parent' => '6000', 'key' => 'employer_tax_expense'],
    ['code' => '6300', 'name' => 'Marketing and advertising', 'type' => 'expense', 'parent' => '6000'],
    ['code' => '6400', 'name' => 'Software and subscriptions', 'type' => 'expense', 'parent' => '6000'],
    ['code' => '6500', 'name' => 'Office and rent', 'type' => 'expense', 'parent' => '6000'],
    ['code' => '6600', 'name' => 'Professional fees', 'type' => 'expense', 'parent' => '6000'],
    ['code' => '6700', 'name' => 'Travel', 'type' => 'expense', 'parent' => '6000'],
    ['code' => '6800', 'name' => 'Bank and payment fees', 'type' => 'expense', 'parent' => '6000'],
    ['code' => '6810', 'name' => 'Network fees', 'type' => 'expense', 'parent' => '6000', 'key' => 'network_fees'],
    ['code' => '6850', 'name' => 'Intercompany expenses', 'type' => 'expense', 'parent' => '6000', 'ic' => true],
    ['code' => '6900', 'name' => 'Other expenses', 'type' => 'expense', 'parent' => '6000'],

    ['code' => '7000', 'name' => 'Finance and other items', 'type' => 'expense', 'postable' => false],
    ['code' => '7100', 'name' => 'Foreign exchange gains and losses', 'type' => 'expense', 'parent' => '7000', 'key' => 'fx_gain_loss'],
    ['code' => '7200', 'name' => 'Interest income', 'type' => 'revenue', 'parent' => '7000'],
    ['code' => '7300', 'name' => 'Interest expense', 'type' => 'expense', 'parent' => '7000'],
    ['code' => '7400', 'name' => 'Crypto revaluation', 'type' => 'expense', 'parent' => '7000', 'key' => 'crypto_revaluation'],
    ['code' => '7500', 'name' => 'Depreciation and amortisation', 'type' => 'expense', 'parent' => '7000'],
    // A gain is a credit, so it lowers this line.
    ['code' => '7600', 'name' => 'Change in value', 'type' => 'expense', 'parent' => '7000', 'key' => 'value_change'],

    ['code' => '8000', 'name' => 'Income tax', 'type' => 'expense', 'postable' => false],
    ['code' => '8100', 'name' => 'Income tax expense', 'type' => 'expense', 'parent' => '8000'],
];
