<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Base Currency
    |--------------------------------------------------------------------------
    |
    | Base currency used for database storage. All amounts stored in database
    | are normalized to this base currency (INR).
    |
    */

    'base' => 'INR',

    /*
    |--------------------------------------------------------------------------
    | Supported Currencies & Exchange Rates (Relative to INR Base)
    |--------------------------------------------------------------------------
    */

    'currencies' => [
        'INR' => [
            'code' => 'INR',
            'name' => 'Indian Rupee',
            'symbol' => '₹',
            'rate' => 1.0000,
            'position' => 'prefix', // ₹100.00
        ],
        'USD' => [
            'code' => 'USD',
            'name' => 'US Dollar',
            'symbol' => '$',
            'rate' => 0.011765, // 1 INR ≈ 0.011765 USD ($1 ≈ ₹85)
            'position' => 'prefix', // $1.18
        ],
        'BGN' => [
            'code' => 'BGN',
            'name' => 'Bulgarian Lev',
            'symbol' => 'лв',
            'rate' => 0.021176, // 1 INR ≈ 0.021176 BGN (1 BGN ≈ 47.22 INR)
            'position' => 'suffix', // 2.12 лв
        ],
        'AED' => [
            'code' => 'AED',
            'name' => 'UAE Dirham',
            'symbol' => 'د.إ',
            'rate' => 0.043206, // 1 INR ≈ 0.043206 AED (1 AED ≈ ₹23.14)
            'position' => 'prefix', // د.إ 100.00
        ],
        'EUR' => [
            'code' => 'EUR',
            'name' => 'Euro',
            'symbol' => '€',
            'rate' => 0.010870, // 1 INR ≈ 0.010870 EUR (€1 ≈ ₹92)
            'position' => 'prefix',
        ],
        'GBP' => [
            'code' => 'GBP',
            'name' => 'British Pound',
            'symbol' => '£',
            'rate' => 0.009259, // 1 INR ≈ 0.009259 GBP (£1 ≈ ₹108)
            'position' => 'prefix',
        ],
        'SGD' => [
            'code' => 'SGD',
            'name' => 'Singapore Dollar',
            'symbol' => 'S$',
            'rate' => 0.015873, // 1 INR ≈ 0.015873 SGD (S$1 ≈ ₹63)
            'position' => 'prefix',
        ],
        'AUD' => [
            'code' => 'AUD',
            'name' => 'Australian Dollar',
            'symbol' => 'A$',
            'rate' => 0.018182, // 1 INR ≈ 0.018182 AUD (A$1 ≈ ₹55)
            'position' => 'prefix',
        ],
        'CAD' => [
            'code' => 'CAD',
            'name' => 'Canadian Dollar',
            'symbol' => 'C$',
            'rate' => 0.016393, // 1 INR ≈ 0.016393 CAD (C$1 ≈ ₹61)
            'position' => 'prefix',
        ],
    ],
];
