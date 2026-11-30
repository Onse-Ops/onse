<?php

namespace App\Ledger\Fx;

use App\Models\Currency;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * Crypto prices in EUR from CoinGecko (spot for today, daily history for
 * past days). Currencies map to CoinGecko ids via currencies.feed_id.
 */
final class CoinGeckoRates implements RateProvider
{
    public function source(): string
    {
        return 'coingecko';
    }

    public function fetch(CarbonImmutable $date, array $currencies): array
    {
        $ids = Currency::query()->whereIn('code', $currencies)->whereNotNull('feed_id')->pluck('code', 'feed_id');

        if ($ids->isEmpty()) {
            return [];
        }

        $base = rtrim((string) config('services.fx.coingecko_url', 'https://api.coingecko.com/api/v3'), '/');
        $http = Http::timeout(15)->retry(2, 1000)->acceptJson()
            ->withHeaders(array_filter(['x-cg-demo-api-key' => config('services.fx.coingecko_key')]));

        $out = [];

        if ($date->isToday()) {
            $json = $http->get("$base/simple/price", ['ids' => $ids->keys()->implode(','), 'vs_currencies' => 'eur'])->throw()->json();

            foreach ($ids as $feedId => $code) {
                $price = $json[$feedId]['eur'] ?? null;
                if (is_numeric($price) && $price > 0) {
                    $out[$code] = (string) BigDecimal::of((string) $price);
                }
            }

            return $out;
        }

        foreach ($ids as $feedId => $code) {
            $json = $http->get("$base/coins/$feedId/history", ['date' => $date->format('d-m-Y'), 'localization' => 'false'])->throw()->json();
            $price = $json['market_data']['current_price']['eur'] ?? null;
            if (is_numeric($price) && $price > 0) {
                $out[$code] = (string) BigDecimal::of((string) $price);
            }
        }

        return $out;
    }
}
