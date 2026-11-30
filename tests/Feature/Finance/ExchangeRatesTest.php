<?php

namespace Tests\Feature\Finance;

use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\FetchExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Models\Currency;
use App\Models\ExchangeRate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

class ExchangeRatesTest extends LedgerTestCase
{
    public function test_cross_rates_and_lookback(): void
    {
        $this->rate('USD', '0.9', '2026-01-09');   // Friday
        $this->rate('UAH', '0.0225', '2026-01-09');
        $rates = app(ExchangeRates::class);

        // Sunday uses Friday's fixing.
        $this->assertSame(0, $rates->rate('USD', 'EUR', '2026-01-11')->compareTo('0.9'));
        $this->assertSame(0, $rates->rate('USD', 'UAH', '2026-01-11')->compareTo('40'));
        $this->assertSame(0, $rates->rate('EUR', 'EUR', '2026-01-11')->compareTo(1));

        $this->expectException(MissingRateException::class);
        $rates->rate('USD', 'EUR', '2026-01-20'); // older than the 7-day lookback
    }

    public function test_fetch_combines_all_feeds_and_keeps_manual_rates(): void
    {
        $day = CarbonImmutable::parse('2026-01-15');
        ExchangeRate::query()->create(['currency_code' => 'GBP', 'date' => '2026-01-15', 'eur_value' => '1.2', 'source' => 'manual']);

        Http::fake([
            'api.frankfurter.dev/*' => Http::response(['base' => 'EUR', 'rates' => ['USD' => 1.25, 'GBP' => 0.8, 'JPY' => 160]]),
            'bank.gov.ua/*' => Http::response([['cc' => 'EUR', 'rate' => 44.5]]),
            'api.coingecko.com/*' => Http::response(['prices' => [[$day->getTimestampMs(), 0.92]]]),
        ]);

        $result = app(FetchExchangeRates::class)->handle($day);

        $this->assertSame([], $result['failed']);
        $value = fn (string $code) => BigDecimal::of(ExchangeRate::query()->where('currency_code', $code)->whereDate('date', '2026-01-15')->value('eur_value'));
        $this->assertSame(0, $value('USD')->compareTo('0.8'));                // 1 / 1.25
        $this->assertSame(0, $value('GBP')->compareTo('1.2'));                // manual kept
        // 12 places: SQLite stores numerics as floats (Postgres keeps all 18).
        $this->assertSame('0.022471910112', (string) $value('UAH')->toScale(12, RoundingMode::HalfUp));
        $this->assertSame(0, $value('USDT')->compareTo('0.92'));
        $this->assertDatabaseMissing('exchange_rates', ['currency_code' => 'JPY']); // JPY is not active
    }

    public function test_crypto_backfill_makes_one_request_per_coin(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'UTC'));
        $start = CarbonImmutable::parse('2026-11-01', 'UTC');
        $prices = [];
        for ($i = 0; $i < 30; $i++) {
            $prices[] = [$start->addDays($i)->getTimestampMs(), 0.9 + $i / 1000];
        }
        $prices[] = [$start->addDays(28)->addHours(12)->getTimestampMs(), 5]; // a later point the same day is ignored
        Http::fake([
            'api.coingecko.com/*' => Http::response(['prices' => $prices]),
            'api.frankfurter.dev/*' => Http::response(['base' => 'EUR', 'rates' => []]),
            'bank.gov.ua/*' => Http::response([]),
        ]);

        // 29 past days (today would use the spot price).
        $this->artisan('fx:fetch', ['--date' => '2026-11-29', '--days' => 29])->assertSuccessful();

        $coins = Currency::query()->where('is_active', true)->whereNotNull('feed_id')->count();
        $this->assertGreaterThan(1, $coins);
        $this->assertCount($coins, Http::recorded(fn ($request) => str_contains($request->url(), 'coingecko'))); // one per coin, not per day
        $usdt = fn (string $d) => (string) BigDecimal::of(ExchangeRate::query()->where('currency_code', 'USDT')->whereDate('date', $d)->value('eur_value'))->toScale(3, RoundingMode::HalfUp);
        $this->assertSame('0.900', $usdt('2026-11-01'));
        $this->assertSame('0.928', $usdt('2026-11-29'));
    }

    public function test_one_failing_feed_does_not_stop_the_others(): void
    {
        Http::fake([
            'api.frankfurter.dev/*' => Http::response('down', 503),
            'bank.gov.ua/*' => Http::response([['cc' => 'EUR', 'rate' => 44.5]]),
            'api.coingecko.com/*' => Http::response([], 200),
        ]);

        $result = app(FetchExchangeRates::class)->handle(CarbonImmutable::parse('2026-01-15'));

        $this->assertSame(['ecb'], $result['failed']);
        $this->assertDatabaseHas('exchange_rates', ['currency_code' => 'UAH', 'source' => 'nbu']);
    }

    public function test_fetch_command_reports_failures(): void
    {
        Http::fake(['*' => Http::response('down', 500)]);

        $this->artisan('fx:fetch', ['--date' => '2026-01-15'])->assertFailed();
    }
}
