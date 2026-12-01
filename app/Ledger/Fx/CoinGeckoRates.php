<?php

namespace App\Ledger\Fx;

use App\Models\Currency;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Crypto prices in EUR from CoinGecko (spot for today, daily history for
 * past days). Currencies map to CoinGecko ids via currencies.feed_id.
 *
 * Past days come from one `market_chart/range` call per coin covering about
 * a year around the date, kept for the life of this object: a backfill
 * (`fx:fetch --days=60`) makes one request per coin instead of one per coin
 * per day, which the free API throttles.
 *
 * Fiat currencies no central-bank feed here publishes (RUB…, see
 * services.fx.market_fiat) are priced through USDT: EUR value of 1 RUB =
 * USDT in EUR / USDT in RUB.
 */
final class CoinGeckoRates implements RateProvider
{
    private const BRIDGE = 'tether';

    /** @var array<string, array{from: string, to: string, prices: array<string, string>}> "feed id|vs" => loaded window */
    private array $history = [];

    public function source(): string
    {
        return 'coingecko';
    }

    public function fetch(CarbonImmutable $date, array $currencies): array
    {
        $ids = Currency::query()->whereIn('code', $currencies)->whereNotNull('feed_id')->pluck('code', 'feed_id');
        /** @var list<string> $fiat */
        $fiat = array_values(array_diff(array_intersect((array) config('services.fx.market_fiat', []), $currencies), ['EUR']));

        if ($ids->isEmpty() && $fiat === []) {
            return [];
        }

        $base = rtrim((string) config('services.fx.coingecko_url', 'https://api.coingecko.com/api/v3'), '/');
        $http = Http::timeout(15)
            // The free API answers 429 when called in quick succession: back
            // off and retry that (and dropped connections), nothing else.
            ->retry([1000, 5000, 15000], 0, fn (Throwable $e) => $e instanceof ConnectionException
                || ($e instanceof RequestException && $e->response->status() === 429))
            ->acceptJson()
            ->withHeaders(array_filter(['x-cg-demo-api-key' => config('services.fx.coingecko_key')]));

        $out = [];

        if ($date->isToday()) {
            $feeds = $ids->keys()->map(fn ($id) => (string) $id)->all();
            $json = $http->get("$base/simple/price", [
                'ids' => implode(',', array_unique([...$feeds, ...($fiat !== [] ? [self::BRIDGE] : [])])),
                'vs_currencies' => implode(',', ['eur', ...array_map('strtolower', $fiat)]),
            ])->throw()->json();

            foreach ($ids as $feedId => $code) {
                $price = $json[$feedId]['eur'] ?? null;
                if (is_numeric($price) && $price > 0) {
                    $out[$code] = (string) BigDecimal::of((string) $price);
                }
            }
            foreach ($fiat as $code) {
                $value = $this->cross($json[self::BRIDGE]['eur'] ?? null, $json[self::BRIDGE][strtolower($code)] ?? null);
                if ($value !== null) {
                    $out[$code] = $value;
                }
            }

            return $out;
        }

        foreach ($ids as $feedId => $code) {
            $price = $this->historical($http, $base, (string) $feedId, $date);
            if ($price !== null) {
                $out[$code] = $price;
            }
        }
        if ($fiat !== []) {
            $bridgeEur = $this->historical($http, $base, self::BRIDGE, $date);
            foreach ($fiat as $code) {
                $value = $this->cross($bridgeEur, $this->historical($http, $base, self::BRIDGE, $date, strtolower($code)));
                if ($value !== null) {
                    $out[$code] = $value;
                }
            }
        }

        return $out;
    }

    /** EUR value of 1 unit of a fiat currency from the bridge's price in EUR and in that currency. */
    private function cross(mixed $inEur, mixed $inFiat): ?string
    {
        if (! is_numeric($inEur) || ! is_numeric($inFiat) || $inEur <= 0 || $inFiat <= 0) {
            return null;
        }

        return (string) BigDecimal::of((string) $inEur)->dividedBy(BigDecimal::of((string) $inFiat), 18, RoundingMode::HalfUp);
    }

    /** Price in `$vs` at the start of $date (UTC), from the cached window or a new one. */
    private function historical(PendingRequest $http, string $base, string $feedId, CarbonImmutable $date, string $vs = 'eur'): ?string
    {
        $day = $date->toDateString();
        $memo = "$feedId|$vs";
        $window = $this->history[$memo] ?? null;

        if ($window === null || $day < $window['from'] || $day > $window['to']) {
            $now = CarbonImmutable::now('UTC');
            // The free API serves the last 365 days; stay inside that when the date allows.
            $from = $date->subDays(180)->max($now->subDays(364))->min($date)->startOfDay();
            $to = $date->addDays(180)->min($now);

            $json = $http->get("$base/coins/$feedId/market_chart/range", [
                'vs_currency' => $vs,
                'from' => $from->getTimestamp(),
                'to' => $to->getTimestamp(),
            ])->throw()->json();

            // Daily points sit at 00:00 UTC; keep the first point of each day.
            $prices = [];
            foreach (is_array($json['prices'] ?? null) ? $json['prices'] : [] as $point) {
                if (! is_array($point) || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null) || $point[1] <= 0) {
                    continue;
                }
                $key = CarbonImmutable::createFromTimestampMs($point[0], 'UTC')->toDateString();
                $prices[$key] ??= (string) BigDecimal::of((string) $point[1]);
            }

            $window = $this->history[$memo] = ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'prices' => $prices];
        }

        return $window['prices'][$day] ?? null;
    }
}
