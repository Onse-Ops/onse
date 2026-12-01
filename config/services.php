<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Exchange-rate feeds (App\Ledger\Fx). CoinGecko works without a key at
    // low volume; a free demo key raises the limit.
    'fx' => [
        'frankfurter_url' => env('FX_FRANKFURTER_URL', 'https://api.frankfurter.dev/v1'),
        'nbu_url' => env('FX_NBU_URL', 'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange'),
        'coingecko_url' => env('FX_COINGECKO_URL', 'https://api.coingecko.com/api/v3'),
        'coingecko_key' => env('COINGECKO_API_KEY'),
        // Fiat currencies the ECB and NBU do not publish: priced on CoinGecko
        // through USDT (EUR value = USDT in EUR / USDT in that currency).
        'market_fiat' => array_values(array_filter(explode(',', (string) env('FX_MARKET_FIAT', 'RUB,AED,ARS,BDT,BHD,CLP,GEL,KWD,LKR,NGN,PKR,SAR,TWD,VND')))),
    ],

    'authentik' => [
        'base_url' => env('AUTHENTIK_BASE_URL'),
        'client_id' => env('AUTHENTIK_CLIENT_ID'),
        'client_secret' => env('AUTHENTIK_CLIENT_SECRET'),
        'redirect' => env('AUTHENTIK_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/auth/authentik/callback'),
    ],

];
