<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Support\IsoCodes;
use Brick\Money\Currency as IsoCurrency;
use Illuminate\Database\Seeder;
use Throwable;

/**
 * ISO 4217 fiat currencies plus the crypto assets we track (PRD §6).
 * Idempotent; never changes a currency an admin has edited.
 */
class CurrencySeeder extends Seeder
{
    /**
     * code => [name, kind, decimals, CoinGecko id]. Crypto uses full on-chain
     * precision (18): chains report e.g. BSC USDT with 18 decimals.
     */
    public const CRYPTO = [
        'BTC' => ['Bitcoin', 'crypto', 18, 'bitcoin'],
        'ETH' => ['Ether', 'crypto', 18, 'ethereum'],
        'USDT' => ['Tether USD', 'stablecoin', 18, 'tether'],
        'USDC' => ['USD Coin', 'stablecoin', 18, 'usd-coin'],
        'TRX' => ['TRON', 'crypto', 18, 'tron'],
        'BNB' => ['BNB', 'crypto', 18, 'binancecoin'],
        'POL' => ['Polygon', 'crypto', 18, 'polygon-ecosystem-token'],
    ];

    /** Shown first in currency pickers and fetched by default. */
    public const COMMON_FIAT = ['EUR', 'USD', 'GBP', 'UAH', 'CHF', 'PLN', 'CZK', 'SEK', 'NOK', 'DKK', 'CAD', 'AED'];

    public function run(): void
    {
        $existing = Currency::query()->pluck('code')->flip();

        foreach (IsoCodes::currencies() as $code) {
            if ($existing->has($code)) {
                continue;
            }

            try {
                $iso = IsoCurrency::of($code);
                [$name, $decimals] = [$iso->getName(), $iso->getDefaultFractionDigits()];
            } catch (Throwable) {
                [$name, $decimals] = [$code, 2];
            }

            Currency::query()->create([
                'code' => $code,
                'name' => $name,
                'kind' => 'fiat',
                'decimals' => $decimals,
                // Only common currencies are fetched daily; others can be
                // switched on when an entity starts using them.
                'is_active' => in_array($code, self::COMMON_FIAT, true),
            ]);
        }

        foreach (self::CRYPTO as $code => [$name, $kind, $decimals, $feed]) {
            if (! $existing->has($code)) {
                Currency::query()->create(['code' => $code, 'name' => $name, 'kind' => $kind, 'decimals' => $decimals, 'feed_id' => $feed, 'is_active' => true]);
            }
        }
    }
}
