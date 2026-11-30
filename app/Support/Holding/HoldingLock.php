<?php

namespace App\Support\Holding;

use Illuminate\Support\Facades\DB;

/**
 * Transaction-scoped lock serialising changes to the ownership graph.
 * Postgres: an advisory lock released at commit/rollback. Other drivers
 * (SQLite in tests) already serialise writers.
 */
final class HoldingLock
{
    private const KEY = 7_340_001; // arbitrary, unique to the ownership graph

    public static function acquire(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(?)', [self::KEY]);
        }
    }
}
