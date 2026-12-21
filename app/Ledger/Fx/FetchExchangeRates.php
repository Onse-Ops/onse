<?php

namespace App\Ledger\Fx;

use App\Models\Currency;
use App\Models\ExchangeRate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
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
     * Active currencies, and any currency the books, commitments or pay already use (a pay
     * record in RUB needs RUB rates even if nobody switched it on).
     *
     * @return Builder<Currency>
     */
    public static function wantedCurrencies(): Builder
    {
        $used = collect(['money_accounts', 'commitments', 'compensations', 'payroll_lines'])
            ->flatMap(fn (string $table) => DB::table($table)->distinct()->pluck('currency_code'))
            ->merge(DB::table('entities')->distinct()->pluck('functional_currency'));

        return Currency::query()->where('code', '!=', 'EUR')
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('code', $used->filter()->unique()->values()->all()));
    }

    /**
     * @return array{saved: int, failed: list<string>}
     */
    public function handle(CarbonImmutable $date): array
    {
        $wanted = array_values(self::wantedCurrencies()->pluck('code')->map(fn ($c) => (string) $c)->all());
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
