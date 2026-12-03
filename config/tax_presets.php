<?php

/*
|--------------------------------------------------------------------------
| Tax rate presets by country (App\Invoicing\TaxPresets)
|--------------------------------------------------------------------------
|
| Starting points a company can add in one click and edit afterwards; they
| are not tax advice. `standard` is the headline VAT/GST rate. Countries not
| listed (offshore jurisdictions, the US) start with "No tax"; US state sales
| tax is added by hand.
|
*/

return [
    // EU member states: VAT with the intra-EU reverse charge.
    'eu' => [
        'AT' => 20, 'BE' => 21, 'BG' => 20, 'HR' => 25, 'CY' => 19, 'CZ' => 21, 'DK' => 25, 'EE' => 24,
        'FI' => 25.5, 'FR' => 20, 'DE' => 19, 'GR' => 24, 'HU' => 27, 'IE' => 23, 'IT' => 22, 'LV' => 21,
        'LT' => 21, 'LU' => 17, 'MT' => 18, 'NL' => 21, 'PL' => 23, 'PT' => 23, 'RO' => 21, 'SK' => 23,
        'SI' => 22, 'ES' => 21, 'SE' => 25,
    ],

    // Other VAT/GST countries: name of the tax and its standard rate.
    'other' => [
        'GB' => ['VAT', 20], 'CH' => ['VAT', 8.1], 'LI' => ['VAT', 8.1], 'NO' => ['VAT', 25], 'IS' => ['VAT', 24],
        'UA' => ['VAT', 20], 'GE' => ['VAT', 18], 'RS' => ['VAT', 20], 'TR' => ['VAT', 20],
        'AE' => ['VAT', 5], 'SA' => ['VAT', 15], 'BH' => ['VAT', 10], 'OM' => ['VAT', 5],
        'SG' => ['GST', 9], 'AU' => ['GST', 10], 'NZ' => ['GST', 15], 'CA' => ['GST', 5], 'IN' => ['GST', 18],
        'JP' => ['Consumption tax', 10], 'MU' => ['VAT', 15], 'IM' => ['VAT', 20], 'JE' => ['GST', 5],
    ],

    'notes' => [
        'eu_reverse_charge' => 'Reverse charge: VAT to be accounted for by the recipient (Article 196, Council Directive 2006/112/EC).',
        'eu_outside' => 'Place of supply outside the EU: not subject to EU VAT.',
        'reverse_charge' => 'Reverse charge: the customer accounts for the tax.',
        'outside' => 'Supply outside the scope of :tax.',
        'exempt' => 'Exempt from :tax.',
    ],
];
