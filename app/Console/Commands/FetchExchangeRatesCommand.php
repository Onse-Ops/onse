<?php

namespace App\Console\Commands;

use App\Ledger\Fx\FetchExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class FetchExchangeRatesCommand extends Command
{
    protected $signature = 'fx:fetch {--date= : Day to fetch (YYYY-MM-DD), default today} {--days=1 : How many days back from --date}';

    protected $description = 'Fetch exchange rates (ECB, NBU, CoinGecko)';

    public function handle(FetchExchangeRates $fetch): int
    {
        $end = CarbonImmutable::parse($this->option('date') ?? 'today')->startOfDay();
        $days = max(1, (int) $this->option('days'));
        $failed = false;

        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $end->subDays($i);
            $result = $fetch->handle($day);
            $this->line(sprintf('%s: %d rates%s', $day->toDateString(), $result['saved'], $result['failed'] ? ' (failed: '.implode(', ', $result['failed']).')' : ''));
            $failed = $failed || $result['failed'] !== [];
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
