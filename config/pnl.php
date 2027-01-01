<?php

/*
| Default P&L structure (PRD §8.1). `kind` = line | subtotal; a subtotal is
| the running result of every line above it. `type` tells how a line is
| shown: revenue lines as income, expense lines as costs (both positive).
| `accounts` maps chart-of-accounts template codes to a line; children of a
| mapped account follow their parent.
*/

return [
    'lines' => [
        ['code' => 'revenue', 'name' => 'Revenue', 'kind' => 'line', 'type' => 'revenue'],
        ['code' => 'cogs', 'name' => 'Cost of sales', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'gross_profit', 'name' => 'Gross profit', 'kind' => 'subtotal', 'type' => 'revenue'],
        ['code' => 'payroll', 'name' => 'Payroll', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'contractors', 'name' => 'Contractors', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'marketing', 'name' => 'Marketing', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'software', 'name' => 'Software', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'office', 'name' => 'Office', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'professional_fees', 'name' => 'Professional fees', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'travel', 'name' => 'Travel', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'network_fees', 'name' => 'Bank and network fees', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'other_opex', 'name' => 'Other operating expenses', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'ebitda', 'name' => 'EBITDA', 'kind' => 'subtotal', 'type' => 'revenue'],
        ['code' => 'da', 'name' => 'Depreciation and amortisation', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'finance', 'name' => 'Interest, FX and revaluation', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'tax', 'name' => 'Income tax', 'kind' => 'line', 'type' => 'expense'],
        ['code' => 'net_profit', 'name' => 'Net profit', 'kind' => 'subtotal', 'type' => 'revenue'],
    ],

    'accounts' => [
        '4100' => 'revenue', '4200' => 'revenue', '4800' => 'revenue', '4900' => 'revenue',
        '5100' => 'cogs', '5200' => 'cogs',
        '6100' => 'payroll', '6200' => 'payroll',
        '6150' => 'contractors',
        '6300' => 'marketing',
        '6400' => 'software',
        '6500' => 'office',
        '6600' => 'professional_fees',
        '6700' => 'travel',
        '6800' => 'network_fees', '6810' => 'network_fees',
        '6850' => 'other_opex', '6900' => 'other_opex',
        '7100' => 'finance', '7200' => 'finance', '7300' => 'finance', '7400' => 'finance', '7600' => 'finance',
        '7500' => 'da',
        '8100' => 'tax',
    ],

    // Over-budget alert: a cost line this many percent above budget in a month.
    'alert_percent' => 10,
];
