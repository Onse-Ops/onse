<?php

namespace App\Ledger\Reports;

use App\Enums\JournalStatus;
use App\Enums\JournalType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The raw material of the overview reports: the chart of the entities in
 * scope (with what each account is: money account, intercompany, its root
 * section) and posted debit/credit sums per account, by month.
 */
final class LedgerTotals
{
    /**
     * Every account of the entities, by id.
     *
     * @param  list<int>  $entityIds
     * @return Collection<int, ChartAccount>
     */
    public function accounts(array $entityIds): Collection
    {
        $rows = DB::table('gl_accounts as a')
            ->leftJoin('money_accounts as m', 'm.gl_account_id', '=', 'a.id')
            ->leftJoin('persons as pe', 'pe.id', '=', 'm.person_id')
            ->whereIn('a.entity_id', $entityIds)
            ->orderBy('a.code')
            ->get(['a.id', 'a.entity_id', 'a.code', 'a.name', 'a.type', 'a.parent_id', 'a.system_key', 'a.is_intercompany', 'a.counterpart_entity_id',
                'm.type as money_type', 'm.name as money_name', 'pe.preferred_name', 'pe.legal_name'])
            ->keyBy('id');

        $out = [];
        foreach ($rows as $id => $r) {
            // Root first: the chain of ancestors down to the account itself.
            $path = [(int) $id];
            $ic = (bool) $r->is_intercompany || $r->counterpart_entity_id !== null;
            $parent = $r->parent_id;
            $guard = 0;
            while ($parent !== null && isset($rows[$parent]) && $guard++ < 20) {
                array_unshift($path, (int) $parent);
                $ic = $ic || (bool) $rows[$parent]->is_intercompany;
                $parent = $rows[$parent]->parent_id;
            }
            $out[(int) $id] = new ChartAccount(
                id: (int) $id,
                entityId: (int) $r->entity_id,
                code: (string) $r->code,
                name: (string) $r->name,
                type: (string) $r->type,
                systemKey: $r->system_key,
                ic: $ic,
                moneyType: $r->money_type,
                moneyName: $r->money_name,
                person: $r->preferred_name ?: $r->legal_name,
                path: $path,
            );
        }

        return collect($out);
    }

    /**
     * Posted sums per entity, account and month within [from, to] (from null
     * = since the beginning). $moneyOnly leaves out value updates and their
     * reversals: entries that say what something is worth, not what moved.
     *
     * @param  list<int>  $entityIds
     * @return Collection<int, MonthlySum>
     */
    public function monthly(array $entityIds, ?CarbonImmutable $from, CarbonImmutable $to, bool $moneyOnly = false): Collection
    {
        $month = ReportScope::monthSql();

        return DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', JournalStatus::Posted->value)
            ->whereIn('e.entity_id', $entityIds)
            ->when($moneyOnly, fn ($q) => $q->leftJoin('journal_entries as o', 'o.id', '=', 'e.reversal_of_id')
                ->where('e.type', '!=', JournalType::Value->value)
                ->where(fn ($w) => $w->whereNull('o.id')->orWhere('o.type', '!=', JournalType::Value->value)))
            ->when($from, fn ($q) => $q->whereDate('e.date', '>=', $from->toDateString()))
            ->whereDate('e.date', '<=', $to->toDateString())
            ->groupBy('e.entity_id', 'l.gl_account_id', DB::raw($month))
            ->selectRaw("e.entity_id, l.gl_account_id as account_id, {$month} as month, sum(l.debit) as debit, sum(l.credit) as credit, count(distinct e.id) as entries")
            ->get()
            ->map(fn (object $r) => new MonthlySum(
                (int) $r->entity_id,
                (int) $r->account_id,
                (string) $r->month,
                (string) $r->debit,
                (string) $r->credit,
                (int) $r->entries,
            ));
    }

    /**
     * The first posted date of the entities, if any.
     *
     * @param  list<int>  $entityIds
     */
    public function firstDate(array $entityIds): ?CarbonImmutable
    {
        $date = DB::table('journal_entries')->where('status', JournalStatus::Posted->value)->whereIn('entity_id', $entityIds)->min('date');

        return $date ? CarbonImmutable::parse((string) $date)->startOfDay() : null;
    }
}
