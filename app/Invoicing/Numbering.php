<?php

namespace App\Invoicing;

use App\Models\Entity;
use Illuminate\Support\Facades\DB;

/**
 * Gapless numbers per company, series and year, taken only when a document is
 * issued (inside its transaction, so a rollback gives the number back).
 *
 *   sales        {prefix}2026-0001
 *   credit_note  {prefix}CN-2026-0001
 *   purchase     BILL-2026-0001 (ours; the supplier's number is the reference)
 */
final class Numbering
{
    public const SALES = 'sales';

    public const CREDIT_NOTE = 'credit_note';

    public const PURCHASE = 'purchase';

    public function next(Entity $entity, string $series, int $year): string
    {
        return DB::transaction(function () use ($entity, $series, $year) {
            DB::table('invoice_counters')->insertOrIgnore(['entity_id' => $entity->id, 'series' => $series, 'year' => $year, 'last_number' => 0]);
            $counter = DB::table('invoice_counters')->where(['entity_id' => $entity->id, 'series' => $series, 'year' => $year])->lockForUpdate()->first();
            $next = (int) $counter->last_number + 1;
            DB::table('invoice_counters')->where('id', $counter->id)->update(['last_number' => $next]);

            return self::format($entity, $series, $year, $next);
        });
    }

    /** What the next number will look like (for the settings page). */
    public static function preview(Entity $entity, string $series, int $year): string
    {
        $last = (int) DB::table('invoice_counters')->where(['entity_id' => $entity->id, 'series' => $series, 'year' => $year])->value('last_number');

        return self::format($entity, $series, $year, $last + 1);
    }

    public static function prefix(Entity $entity): string
    {
        return filled($entity->invoice_prefix) ? (string) $entity->invoice_prefix : $entity->code.'-';
    }

    private static function format(Entity $entity, string $series, int $year, int $n): string
    {
        $seq = str_pad((string) $n, 4, '0', STR_PAD_LEFT);

        return match ($series) {
            self::SALES => self::prefix($entity)."{$year}-{$seq}",
            self::CREDIT_NOTE => self::prefix($entity)."CN-{$year}-{$seq}",
            default => "BILL-{$year}-{$seq}",
        };
    }
}
