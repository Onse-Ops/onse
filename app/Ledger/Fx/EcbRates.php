<?php

namespace App\Ledger\Fx;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * ECB reference rates via the Frankfurter API (no key). Rates come as
 * "1 EUR = r units", so the EUR value of one unit is 1 / r.
 */
final class EcbRates implements RateProvider
{
    /** Shorter where a person waits for the answer. */
    public function __construct(private readonly int $timeout = 15, private readonly int $tries = 2) {}

    public function source(): string
    {
        return 'ecb';
    }

    public function fetch(CarbonImmutable $date, array $currencies): array
    {
        $base = rtrim((string) config('services.fx.frankfurter_url', 'https://api.frankfurter.dev/v1'), '/');
        $path = $date->isToday() ? 'latest' : $date->toDateString();

        $json = Http::timeout($this->timeout)->retry($this->tries, 500)->acceptJson()
            ->get("$base/$path", ['base' => 'EUR'])
            ->throw()
            ->json();

        $out = [];
        foreach ((array) ($json['rates'] ?? []) as $code => $perEur) {
            if (in_array($code, $currencies, true) && is_numeric($perEur) && $perEur > 0) {
                $out[$code] = (string) BigDecimal::one()->dividedBy((string) $perEur, 18, RoundingMode::HalfUp);
            }
        }

        return $out;
    }
}
