<?php

namespace App\Support\Health;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Is this instance working, not just running: database, cache, a scheduler
 * that ran recently, and the queue. Read by `/health` for monitors (and the
 * hosted control plane); the scheduler leaves its heartbeat every minute.
 */
class HealthCheck
{
    public const HEARTBEAT_KEY = 'onse:scheduler:heartbeat';

    /** The scheduler counts as down after this long without a heartbeat. */
    public const SCHEDULER_STALE_SECONDS = 300;

    public static function beat(): void
    {
        Cache::forever(self::HEARTBEAT_KEY, now()->getTimestamp());
    }

    /**
     * @return array{ok: bool, checks: array<string, array<string, mixed>>}
     */
    public function run(): array
    {
        $checks = [
            'database' => $this->database(),
            'cache' => $this->cache(),
            'scheduler' => $this->scheduler(),
            'queue' => $this->queue(),
        ];

        return [
            'ok' => collect($checks)->every(fn (array $check) => $check['ok']),
            'checks' => $checks,
        ];
    }

    /** @return array<string, mixed> */
    private function database(): array
    {
        try {
            $start = hrtime(true);
            DB::select('select 1');

            return ['ok' => true, 'ms' => round((hrtime(true) - $start) / 1e6, 1)];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => class_basename($e)];
        }
    }

    /** @return array<string, mixed> */
    private function cache(): array
    {
        try {
            $value = bin2hex(random_bytes(4));
            Cache::put('onse:health:probe', $value, 60);

            return ['ok' => Cache::get('onse:health:probe') === $value];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => class_basename($e)];
        }
    }

    /**
     * No heartbeat yet (a fresh start) is not a failure; a stale one is.
     *
     * @return array<string, mixed>
     */
    private function scheduler(): array
    {
        try {
            $last = Cache::get(self::HEARTBEAT_KEY);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => class_basename($e)];
        }

        if (! is_numeric($last)) {
            return ['ok' => true, 'last_run_seconds_ago' => null];
        }

        $ago = max(0, now()->getTimestamp() - (int) $last);

        return ['ok' => $ago <= self::SCHEDULER_STALE_SECONDS, 'last_run_seconds_ago' => $ago];
    }

    /** @return array<string, mixed> */
    private function queue(): array
    {
        try {
            return [
                'ok' => true,
                'pending' => Queue::size(),
                'failed_24h' => DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count(),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => class_basename($e)];
        }
    }
}
