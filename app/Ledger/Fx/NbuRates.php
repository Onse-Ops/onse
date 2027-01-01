<?php

namespace App\Ledger\Fx;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * National Bank of Ukraine official rates — the ECB does not publish UAH.
 * NBU gives "UAH per unit of X"; the EUR value of one UAH is 1 / (UAH per EUR).
 */
final class NbuRates implements RateProvider
{
    /** Shorter where a person waits for the answer. */
    public function __construct(private readonly int $timeout = 15, private readonly int $tries = 2) {}

    public function source(): string
    {
        return 'nbu';
    }

    public function fetch(CarbonImmutable $date, array $currencies): array
    {
        if (! in_array('UAH', $currencies, true)) {
            return [];
        }

        $url = (string) config('services.fx.nbu_url', 'https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange');

        $rows = Http::timeout($this->timeout)->retry($this->tries, 500)->acceptJson()
            ->get($url, ['valcode' => 'EUR', 'date' => $date->format('Ymd'), 'json' => ''])
            ->throw()
            ->json();

        $uahPerEur = collect((array) $rows)->firstWhere('cc', 'EUR')['rate'] ?? null;

        if (! is_numeric($uahPerEur) || $uahPerEur <= 0) {
            return [];
        }

        return ['UAH' => (string) BigDecimal::one()->dividedBy((string) $uahPerEur, 18, RoundingMode::HalfUp)];
    }
}
