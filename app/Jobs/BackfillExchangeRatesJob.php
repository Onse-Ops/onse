<?php

namespace App\Jobs;

use App\Ledger\Fx\FetchExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Load past exchange rates for a range of days, from Settings → Exchange
 * rates. Works through CHUNK days per job and queues the next chunk, so no
 * job outlives the worker timeout; progress is kept in the cache (STATUS)
 * for the page to show.
 */
class BackfillExchangeRatesJob implements ShouldQueue
{
    use Queueable;

    public const STATUS = 'fx-backfill';

    public const CHUNK = 30;

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public string $from, public string $to, public string $runId) {}

    /**
     * @param  array<string, mixed>  $changes
     */
    public static function report(array $changes): void
    {
        $status = Cache::get(self::STATUS);
        Cache::put(self::STATUS, [...(is_array($status) ? $status : []), ...$changes], now()->addDays(7));
    }

    /** Start (or replace) a backfill. */
    public static function start(CarbonImmutable $from, CarbonImmutable $to, ?int $userId): void
    {
        $runId = bin2hex(random_bytes(8));
        Cache::put(self::STATUS, [
            'run' => $runId, 'state' => 'running', 'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'total' => (int) $from->diffInDays($to) + 1, 'done' => 0, 'saved' => 0, 'failed' => [], 'by' => $userId,
            'started_at' => now()->toIso8601String(), 'finished_at' => null, 'error' => null,
        ], now()->addDays(7));
        dispatch(new self($from->toDateString(), $to->toDateString(), $runId));
    }

    public function handle(FetchExchangeRates $fetch): void
    {
        $status = Cache::get(self::STATUS);
        // A newer backfill replaced this one.
        if (! is_array($status) || ($status['run'] ?? null) !== $this->runId) {
            return;
        }

        $day = CarbonImmutable::parse($this->from)->startOfDay();
        $to = CarbonImmutable::parse($this->to)->startOfDay();
        $saved = (int) $status['saved'];
        $done = (int) $status['done'];
        $failed = (array) $status['failed'];

        try {
            for ($i = 0; $i < self::CHUNK && $day->lessThanOrEqualTo($to); $i++, $day = $day->addDay()) {
                $result = $fetch->handle($day);
                $saved += $result['saved'];
                $done++;
                $failed = array_values(array_unique([...$failed, ...$result['failed']]));
            }
        } catch (Throwable $e) {
            self::report(['state' => 'failed', 'done' => $done, 'saved' => $saved, 'failed' => $failed, 'error' => $e->getMessage(), 'finished_at' => now()->toIso8601String()]);

            throw $e;
        }

        if ($day->lessThanOrEqualTo($to)) {
            self::report(['done' => $done, 'saved' => $saved, 'failed' => $failed]);
            dispatch(new self($day->toDateString(), $this->to, $this->runId));

            return;
        }

        self::report(['state' => 'done', 'done' => $done, 'saved' => $saved, 'failed' => $failed, 'finished_at' => now()->toIso8601String()]);
    }
}
