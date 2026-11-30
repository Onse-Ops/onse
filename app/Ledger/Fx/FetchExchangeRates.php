<?php

namespace App\Ledger\Fx;

use App\Models\Currency;
use App\Models\ExchangeRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pull the day's rates from every provider. Each provider is independent:
 * one failing feed is logged and the others still land. Manual rates are
 * never overwritten by a feed.
 */
final class FetchExchangeRates
{
    /** @param list<RateProvider> $providers */
    public function __construct(private readonly array $providers) {}

    /**
     * @return array{saved: int, failed: list<string>}
     */
    public function handle(CarbonImmutable $date): array
    {
        $wanted = array_values(Currency::query()->where('is_active', true)->where('code', '!=', 'EUR')->get()
            ->map(fn (Currency $c) => $c->code)->all());
        $saved = 0;
        $failed = [];

        foreach ($this->providers as $provider) {
            try {
                $values = $provider->fetch($date, $wanted);
            } catch (Throwable $e) {
                Log::warning('Exchange rate feed failed', ['source' => $provider->source(), 'error' => $e->getMessage()]);
                $failed[] = $provider->source();

                continue;
            }

            foreach ($values as $code => $eurValue) {
                $existing = ExchangeRate::query()->where('currency_code', $code)->whereDate('date', $date->toDateString())->first();

                if ($existing?->source === 'manual') {
                    continue;
                }

                ($existing ?? new ExchangeRate(['currency_code' => $code, 'date' => $date->toDateString()]))
                    ->fill(['eur_value' => $eurValue, 'source' => $provider->source()])
                    ->save();
                $saved++;
            }
        }

        app(ExchangeRates::class)->flush();

        return ['saved' => $saved, 'failed' => $failed];
    }
}
