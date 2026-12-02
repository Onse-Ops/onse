<?php

/*
|--------------------------------------------------------------------------
| Tracked chains and tokens (PRD §6)
|--------------------------------------------------------------------------
|
| Wallets are read-only: we only read balances and transfers. Tokens are
| allow-listed per chain so airdropped spam never reaches the books.
| `currency` must exist in `currencies` (see CurrencySeeder::CRYPTO).
|
*/

return [

    'chains' => [
        'tron' => [
            'name' => 'TRON',
            'family' => 'tron',
            'native' => ['currency' => 'TRX', 'decimals' => 6],
            'explorer_tx' => 'https://tronscan.org/#/transaction/{hash}',
            'explorer_address' => 'https://tronscan.org/#/address/{address}',
            'tokens' => [
                'USDT' => ['contract' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'decimals' => 6],
                'USDC' => ['contract' => 'TEkxiTehnzSmSe2XqrBj4w32RUN966rdz8', 'decimals' => 6],
            ],
        ],
        'ethereum' => [
            'name' => 'Ethereum',
            'family' => 'evm',
            'chain_id' => 1,
            'native' => ['currency' => 'ETH', 'decimals' => 18],
            'explorer_tx' => 'https://etherscan.io/tx/{hash}',
            'explorer_address' => 'https://etherscan.io/address/{address}',
            'tokens' => [
                'USDT' => ['contract' => '0xdac17f958d2ee523a2206206994597c13d831ec7', 'decimals' => 6],
                'USDC' => ['contract' => '0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48', 'decimals' => 6],
            ],
        ],
        'base' => [
            'name' => 'Base',
            'family' => 'evm',
            'chain_id' => 8453,
            'native' => ['currency' => 'ETH', 'decimals' => 18],
            'explorer_tx' => 'https://basescan.org/tx/{hash}',
            'explorer_address' => 'https://basescan.org/address/{address}',
            'tokens' => [
                'USDC' => ['contract' => '0x833589fcd6edb6e08f4c7c32d4f71b54bda02913', 'decimals' => 6],
            ],
        ],
        'arbitrum' => [
            'name' => 'Arbitrum One',
            'family' => 'evm',
            'chain_id' => 42161,
            'native' => ['currency' => 'ETH', 'decimals' => 18],
            'explorer_tx' => 'https://arbiscan.io/tx/{hash}',
            'explorer_address' => 'https://arbiscan.io/address/{address}',
            'tokens' => [
                'USDT' => ['contract' => '0xfd086bc7cd5c481dcc9c85ebe478a1c0b69fcbb9', 'decimals' => 6],
                'USDC' => ['contract' => '0xaf88d065e77c8cc2239327c5edb3a432268e5831', 'decimals' => 6],
            ],
        ],
        'optimism' => [
            'name' => 'Optimism',
            'family' => 'evm',
            'chain_id' => 10,
            'native' => ['currency' => 'ETH', 'decimals' => 18],
            'explorer_tx' => 'https://optimistic.etherscan.io/tx/{hash}',
            'explorer_address' => 'https://optimistic.etherscan.io/address/{address}',
            'tokens' => [
                'USDT' => ['contract' => '0x94b008aa00579c1307b0ef2c499ad98a8ce58e58', 'decimals' => 6],
                'USDC' => ['contract' => '0x0b2c639c533813f4aa9d7837caf62653d097ff85', 'decimals' => 6],
            ],
        ],
        'polygon' => [
            'name' => 'Polygon',
            'family' => 'evm',
            'chain_id' => 137,
            'native' => ['currency' => 'POL', 'decimals' => 18],
            'explorer_tx' => 'https://polygonscan.com/tx/{hash}',
            'explorer_address' => 'https://polygonscan.com/address/{address}',
            'tokens' => [
                'USDT' => ['contract' => '0xc2132d05d31c914a87c6611c10748aeb04b58e8f', 'decimals' => 6],
                'USDC' => ['contract' => '0x3c499c542cef5e3811e1192ce70d8cc03d5c3359', 'decimals' => 6],
            ],
        ],
        'bsc' => [
            'name' => 'BNB Smart Chain',
            'family' => 'evm',
            'chain_id' => 56,
            'native' => ['currency' => 'BNB', 'decimals' => 18],
            'explorer_tx' => 'https://bscscan.com/tx/{hash}',
            'explorer_address' => 'https://bscscan.com/address/{address}',
            'tokens' => [
                // BSC-pegged stablecoins use 18 decimals.
                'USDT' => ['contract' => '0x55d398326f99059ff775485246999027b3197955', 'decimals' => 18],
                'USDC' => ['contract' => '0x8ac76a51cc950d9822d68b83fe1ad97b32cd580d', 'decimals' => 18],
            ],
        ],
    ],

    'providers' => [
        // One Etherscan V2 key covers every EVM chain above (some chains need
        // a paid plan — see https://docs.etherscan.io/supported-chains).
        'etherscan' => [
            'url' => env('ETHERSCAN_URL', 'https://api.etherscan.io/v2/api'),
            'key' => env('ETHERSCAN_API_KEY'),
        ],
        'trongrid' => [
            'url' => env('TRONGRID_URL', 'https://api.trongrid.io'),
            'key' => env('TRONGRID_API_KEY'),
        ],
    ],

    // Sync cadence (minutes) for the scheduler.
    'sync_every_minutes' => (int) env('WALLET_SYNC_MINUTES', 15),

    // Incoming transfers worth less than this (EUR, at the latest known rate)
    // are dust: address-poisoning spam, offered for one-click ignoring.
    'dust_eur' => (string) env('WALLET_DUST_EUR', '0.10'),

];
