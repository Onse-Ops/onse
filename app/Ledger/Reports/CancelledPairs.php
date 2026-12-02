<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Posted entries that were reversed inside a period, with their reversals:
 * each pair nets to zero, so management views leave both out. A pair is only
 * dropped when both halves fall in the period (otherwise running balances and
 * period totals would change); `sameMonth` also keeps pairs that span months,
 * whose halves convert at different monthly rates.
 */
final class CancelledPairs
{
    /**
     * @param  list<int>|null  $entityIds  null = all entities
     * @return list<int> entry ids (originals and reversals)
     */
    public static function within(CarbonImmutable $from, CarbonImmutable $to, ?array $entityIds = null, bool $sameMonth = false): array
    {
        $pairs = DB::table('journal_entries as r')
            ->join('journal_entries as o', 'o.id', '=', 'r.reversal_of_id')
            ->where('r.status', JournalStatus::Posted->value)
            ->where('o.status', JournalStatus::Posted->value)
            ->when($entityIds !== null, fn ($q) => $q->whereIn('r.entity_id', $entityIds))
            ->whereDate('r.date', '>=', $from->toDateString())->whereDate('r.date', '<=', $to->toDateString())
            ->whereDate('o.date', '>=', $from->toDateString())->whereDate('o.date', '<=', $to->toDateString())
            ->get(['r.id as reversal', 'o.id as original', 'r.date as reversal_date', 'o.date as original_date']);

        $ids = [];
        foreach ($pairs as $p) {
            if ($sameMonth && substr((string) $p->reversal_date, 0, 7) !== substr((string) $p->original_date, 0, 7)) {
                continue;
            }
            $ids[] = (int) $p->reversal;
            $ids[] = (int) $p->original;
        }

        return $ids;
    }
}
