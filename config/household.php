<?php

/*
|--------------------------------------------------------------------------
| Templates of the household edition (App\Modules\Edition::Household)
|--------------------------------------------------------------------------
|
| What a family starts with instead of config/chart_of_accounts.php and
| config/pnl.php. Names are stored in the language of the books, so each one
| needs a translation in lang/*.json (HouseholdEditionTest). `key` marks
| accounts the engine looks up: all of them must be here, under a name a
| family can live with. Codes the engine's reports and ready-made rules know
| (1300, 1350, 1600, 2500, 2550, 6800, 7100, 7300) keep their meaning.
|
*/

return [
    'chart' => [
        ['code' => '1000', 'name' => 'What we own', 'type' => 'asset', 'postable' => false],
        ['code' => '1100', 'name' => 'Money in accounts', 'type' => 'asset', 'parent' => '1000', 'postable' => false, 'key' => 'cash_and_equivalents'],
        ['code' => '1200', 'name' => 'Crypto', 'type' => 'asset', 'parent' => '1000', 'postable' => false, 'key' => 'crypto_assets'],
        ['code' => '1300', 'name' => 'Invoices not paid yet', 'type' => 'asset', 'parent' => '1000', 'key' => 'accounts_receivable'],
        ['code' => '1350', 'name' => 'Lent to people', 'type' => 'asset', 'parent' => '1000', 'key' => 'owed_by_individuals'],
        ['code' => '1400', 'name' => 'Owed by our other books', 'type' => 'asset', 'parent' => '1000', 'postable' => false, 'key' => 'ic_receivables'],
        ['code' => '1450', 'name' => 'VAT to get back', 'type' => 'asset', 'parent' => '1000', 'key' => 'vat_recoverable'],
        ['code' => '1600', 'name' => 'Deposits we get back', 'type' => 'asset', 'parent' => '1000'],
        ['code' => '1700', 'name' => 'Property', 'type' => 'asset', 'parent' => '1000'],
        ['code' => '1750', 'name' => 'Vehicles', 'type' => 'asset', 'parent' => '1000'],
        ['code' => '1800', 'name' => 'Investments', 'type' => 'asset', 'parent' => '1000'],
        ['code' => '1900', 'name' => 'Other things of value', 'type' => 'asset', 'parent' => '1000'],
        ['code' => '1990', 'name' => 'To be sorted', 'type' => 'asset', 'parent' => '1000', 'key' => 'suspense'],

        ['code' => '2000', 'name' => 'What we owe', 'type' => 'liability', 'postable' => false],
        ['code' => '2100', 'name' => 'Bills not paid yet', 'type' => 'liability', 'parent' => '2000', 'key' => 'accounts_payable'],
        ['code' => '2150', 'name' => 'Borrowed from people', 'type' => 'liability', 'parent' => '2000', 'postable' => false, 'key' => 'owed_to_individuals'],
        ['code' => '2200', 'name' => 'Pay owed to household help', 'type' => 'liability', 'parent' => '2000', 'key' => 'salaries_payable'],
        ['code' => '2300', 'name' => 'Taxes to pay', 'type' => 'liability', 'parent' => '2000', 'key' => 'taxes_payable'],
        ['code' => '2310', 'name' => 'VAT to pay', 'type' => 'liability', 'parent' => '2000', 'key' => 'vat_payable'],
        ['code' => '2400', 'name' => 'Owed to our other books', 'type' => 'liability', 'parent' => '2000', 'postable' => false, 'key' => 'ic_payables'],
        ['code' => '2500', 'name' => 'Mortgage and loans', 'type' => 'liability', 'parent' => '2000'],
        ['code' => '2550', 'name' => 'Credit cards', 'type' => 'liability', 'parent' => '2000'],
        ['code' => '2900', 'name' => 'Other debts', 'type' => 'liability', 'parent' => '2000'],

        ['code' => '3000', 'name' => 'Our own money', 'type' => 'equity', 'postable' => false],
        ['code' => '3200', 'name' => 'Left over from earlier years', 'type' => 'equity', 'parent' => '3000', 'key' => 'retained_earnings'],
        ['code' => '3900', 'name' => 'Starting balances', 'type' => 'equity', 'parent' => '3000', 'key' => 'opening_balance'],

        ['code' => '4000', 'name' => 'Income', 'type' => 'revenue', 'postable' => false],
        ['code' => '4010', 'name' => 'Salary', 'type' => 'revenue', 'parent' => '4000'],
        ['code' => '4100', 'name' => 'Own business', 'type' => 'revenue', 'parent' => '4000'],
        ['code' => '4200', 'name' => 'Benefits and pension', 'type' => 'revenue', 'parent' => '4000'],
        ['code' => '4300', 'name' => 'Interest and dividends', 'type' => 'revenue', 'parent' => '4000'],
        ['code' => '4400', 'name' => 'Gifts received', 'type' => 'revenue', 'parent' => '4000'],
        ['code' => '4900', 'name' => 'Other income', 'type' => 'revenue', 'parent' => '4000', 'key' => 'other_income'],
        ['code' => '4950', 'name' => 'From our other books', 'type' => 'revenue', 'parent' => '4000', 'ic' => true],

        ['code' => '5000', 'name' => 'Housing', 'type' => 'expense', 'postable' => false],
        ['code' => '5010', 'name' => 'Rent', 'type' => 'expense', 'parent' => '5000'],
        ['code' => '5020', 'name' => 'Utilities', 'type' => 'expense', 'parent' => '5000'],
        ['code' => '5030', 'name' => 'Internet and phone', 'type' => 'expense', 'parent' => '5000'],
        ['code' => '5040', 'name' => 'Repairs and services', 'type' => 'expense', 'parent' => '5000', 'key' => 'contractor_expense'],
        ['code' => '5050', 'name' => 'Furniture and appliances', 'type' => 'expense', 'parent' => '5000'],
        ['code' => '5060', 'name' => 'Household help', 'type' => 'expense', 'parent' => '5000', 'key' => 'salaries_expense'],

        ['code' => '5100', 'name' => 'Food', 'type' => 'expense', 'postable' => false],
        ['code' => '5110', 'name' => 'Groceries', 'type' => 'expense', 'parent' => '5100'],
        ['code' => '5120', 'name' => 'Eating out', 'type' => 'expense', 'parent' => '5100'],

        ['code' => '5200', 'name' => 'Transport', 'type' => 'expense', 'postable' => false],
        ['code' => '5210', 'name' => 'Fuel', 'type' => 'expense', 'parent' => '5200'],
        ['code' => '5220', 'name' => 'Public transport and taxi', 'type' => 'expense', 'parent' => '5200'],
        ['code' => '5230', 'name' => 'Car upkeep', 'type' => 'expense', 'parent' => '5200'],
        ['code' => '5240', 'name' => 'Parking and tolls', 'type' => 'expense', 'parent' => '5200'],

        ['code' => '5300', 'name' => 'Children', 'type' => 'expense', 'postable' => false],
        ['code' => '5310', 'name' => 'School and childcare', 'type' => 'expense', 'parent' => '5300'],
        ['code' => '5320', 'name' => 'Clubs and activities', 'type' => 'expense', 'parent' => '5300'],
        ['code' => '5330', 'name' => 'Children\'s clothes and toys', 'type' => 'expense', 'parent' => '5300'],

        ['code' => '5400', 'name' => 'Health', 'type' => 'expense', 'postable' => false],
        ['code' => '5410', 'name' => 'Doctors', 'type' => 'expense', 'parent' => '5400'],
        ['code' => '5420', 'name' => 'Pharmacy', 'type' => 'expense', 'parent' => '5400'],
        ['code' => '5430', 'name' => 'Sport', 'type' => 'expense', 'parent' => '5400'],

        ['code' => '5500', 'name' => 'Personal', 'type' => 'expense', 'postable' => false],
        ['code' => '5510', 'name' => 'Clothes and shoes', 'type' => 'expense', 'parent' => '5500'],
        ['code' => '5520', 'name' => 'Beauty and care', 'type' => 'expense', 'parent' => '5500'],
        ['code' => '5530', 'name' => 'Hobbies and fun', 'type' => 'expense', 'parent' => '5500'],

        ['code' => '5600', 'name' => 'Subscriptions', 'type' => 'expense', 'postable' => false],
        ['code' => '5610', 'name' => 'Films, music and games', 'type' => 'expense', 'parent' => '5600'],
        ['code' => '5620', 'name' => 'Apps and storage', 'type' => 'expense', 'parent' => '5600'],

        ['code' => '5700', 'name' => 'Trips', 'type' => 'expense', 'postable' => false],
        ['code' => '5710', 'name' => 'Tickets', 'type' => 'expense', 'parent' => '5700'],
        ['code' => '5720', 'name' => 'Hotels and stays', 'type' => 'expense', 'parent' => '5700'],

        ['code' => '5800', 'name' => 'Giving', 'type' => 'expense', 'postable' => false],
        ['code' => '5810', 'name' => 'Gifts', 'type' => 'expense', 'parent' => '5800'],
        ['code' => '5820', 'name' => 'Donations', 'type' => 'expense', 'parent' => '5800'],

        ['code' => '6000', 'name' => 'Insurance and tax', 'type' => 'expense', 'postable' => false],
        ['code' => '6010', 'name' => 'Insurance', 'type' => 'expense', 'parent' => '6000'],
        ['code' => '6020', 'name' => 'Taxes', 'type' => 'expense', 'parent' => '6000'],
        ['code' => '6030', 'name' => 'Taxes for household help', 'type' => 'expense', 'parent' => '6000', 'key' => 'employer_tax_expense'],

        ['code' => '6700', 'name' => 'Fees and currency', 'type' => 'expense', 'postable' => false],
        ['code' => '6800', 'name' => 'Bank fees', 'type' => 'expense', 'parent' => '6700'],
        ['code' => '6810', 'name' => 'Crypto network fees', 'type' => 'expense', 'parent' => '6700', 'key' => 'network_fees'],
        ['code' => '7100', 'name' => 'Exchange differences', 'type' => 'expense', 'parent' => '6700', 'key' => 'fx_gain_loss'],

        ['code' => '6900', 'name' => 'Other', 'type' => 'expense', 'postable' => false],
        ['code' => '6910', 'name' => 'Everything else', 'type' => 'expense', 'parent' => '6900'],
        ['code' => '6950', 'name' => 'To our other books', 'type' => 'expense', 'parent' => '6900', 'ic' => true],
        ['code' => '7300', 'name' => 'Loan interest', 'type' => 'expense', 'parent' => '6900'],

        ['code' => '7000', 'name' => 'Change in value', 'type' => 'expense', 'postable' => false],
        ['code' => '7400', 'name' => 'Crypto price changes', 'type' => 'expense', 'parent' => '7000', 'key' => 'crypto_revaluation'],
        ['code' => '7600', 'name' => 'Change in value of things', 'type' => 'expense', 'parent' => '7000', 'key' => 'value_change'],
    ],

    'pnl' => [
        'lines' => [
            ['code' => 'income', 'name' => 'Income', 'kind' => 'line', 'type' => 'revenue'],
            ['code' => 'housing', 'name' => 'Housing', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'food', 'name' => 'Food', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'transport', 'name' => 'Transport', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'children', 'name' => 'Children', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'health', 'name' => 'Health', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'personal', 'name' => 'Personal', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'subscriptions', 'name' => 'Subscriptions', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'trips', 'name' => 'Trips', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'giving', 'name' => 'Giving', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'insurance_tax', 'name' => 'Insurance and tax', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'fees', 'name' => 'Fees and currency', 'kind' => 'line', 'type' => 'expense'],
            ['code' => 'other', 'name' => 'Other', 'kind' => 'line', 'type' => 'expense'],
            // The last subtotal is the result every page shows; what things are worth is not money left.
            ['code' => 'left_over', 'name' => 'Left over', 'kind' => 'subtotal', 'type' => 'revenue'],
            ['code' => 'value_change', 'name' => 'Change in value', 'kind' => 'line', 'type' => 'expense'],
        ],

        'accounts' => [
            '4010' => 'income', '4100' => 'income', '4200' => 'income', '4300' => 'income', '4400' => 'income', '4900' => 'income', '4950' => 'income',
            '5010' => 'housing', '5020' => 'housing', '5030' => 'housing', '5040' => 'housing', '5050' => 'housing', '5060' => 'housing',
            '5110' => 'food', '5120' => 'food',
            '5210' => 'transport', '5220' => 'transport', '5230' => 'transport', '5240' => 'transport',
            '5310' => 'children', '5320' => 'children', '5330' => 'children',
            '5410' => 'health', '5420' => 'health', '5430' => 'health',
            '5510' => 'personal', '5520' => 'personal', '5530' => 'personal',
            '5610' => 'subscriptions', '5620' => 'subscriptions',
            '5710' => 'trips', '5720' => 'trips',
            '5810' => 'giving', '5820' => 'giving',
            '6010' => 'insurance_tax', '6020' => 'insurance_tax', '6030' => 'insurance_tax',
            '6800' => 'fees', '6810' => 'fees', '7100' => 'fees',
            '6910' => 'other', '6950' => 'other', '7300' => 'other',
            '7400' => 'value_change', '7600' => 'value_change',
        ],
    ],

    // Key => where it is offered (App\Documents\DocumentTypes). A dot keeps
    // them apart from the keys made from names owners type.
    'document_types' => [
        'home.lease' => ['counterparties', 'companies'],
        'home.property' => ['companies'],
        'home.insurance' => ['counterparties', 'companies'],
        'home.warranty' => ['counterparties', 'companies'],
        'home.vehicle' => ['companies'],
        'home.identity' => ['companies'],
        'home.health' => ['companies'],
        'home.school' => ['companies'],
        'home.loan' => ['counterparties', 'companies'],
        'tax' => ['companies'],
        'bank' => ['companies'],
        // Also for agreements with people (a nanny), should the module be turned on.
        'contract' => ['people', 'counterparties', 'companies'],
        'other' => ['people', 'counterparties', 'companies'],
    ],
];
