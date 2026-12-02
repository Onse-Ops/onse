<?php

namespace App\Ledger\Reports;

use App\Ledger\Money;
use App\Pnl\PnlReport;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Every category and subcategory that moved in a period, as a tree of the
 * chart of accounts with month (or year) columns. Income first, then costs,
 * then the balance sheet (owners' money, loans, receivables, payables…).
 * Money accounts are left out: they are where the money sits, not what it
 * was for. Across entities, accounts with the same code and name are one
 * row, converted at each month's average rate; intercompany accounts cancel
 * out and are left out.
 */
final class CategoryTree
{
    /** Root types in the order they are shown, and whether a credit is shown positive. */
    private const ROOTS = ['revenue' => true, 'expense' => false, 'equity' => true, 'liability' => true, 'asset' => false];

    public function __construct(private readonly LedgerTotals $totals, private readonly PnlReport $report) {}

    /**
     * @return array{columns: list<array{key: string, label: string}>, granularity: string, rows: list<array<string, mixed>>, currency: string, missingRates: list<string>, rates: list<array<string, mixed>>}
     */
    public function build(ReportScope $scope, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ids = $scope->ids();
        $accounts = $this->totals->accounts($ids);
        $months = $this->months($from, $to);
        $byYear = count($months) > 13;
        $columns = $byYear
            ? array_values(array_unique(array_map(fn (string $m) => substr($m, 0, 4), $months)))
            : $months;

        $currencies = $scope->entities->pluck('functional_currency', 'id');
        // Keys are never numeric, so PHP keeps them strings.
        $key = fn (ChartAccount $a): string => $scope->consolidated ? $a->code.'|'.mb_strtolower($a->name) : 'a'.$a->id;
        /** @var array<string, CategoryNode> $nodes */
        $nodes = [];
        $missing = [];

        foreach ($this->totals->monthly($ids, $from, $to) as $sum) {
            $account = $accounts->get($sum->account_id);
            if ($account === null || $account->moneyType !== null || ($scope->consolidated && $account->ic)) {
                continue;
            }
            // Contribution: credit − debit, in the report currency.
            $net = BigDecimal::of($sum->credit)->minus(BigDecimal::of($sum->debit));
            $currency = (string) $currencies[$account->entityId];
            $value = $this->report->convertForMonth($net, $currency, $scope->currency, $sum->month);
            if ($value === null) {
                $missing[] = "{$currency}/{$scope->currency} {$sum->month}";

                continue;
            }
            $column = $byYear ? substr($sum->month, 0, 4) : $sum->month;
            $root = $accounts->get($account->path[0]) ?? $account;

            // The account and every header above it.
            $parentKey = null;
            foreach ($account->path as $depth => $id) {
                $node = $accounts->get($id) ?? $account;
                $k = $key($node);
                $nodes[$k] ??= new CategoryNode($k, $node->code, $node->name, $root->type, $parentKey, $depth);
                $nodes[$k]->add($column, $value, $sum->entries);
                $parentKey = $k;
            }
            $nodes[$key($account)]->links[$account->id] = ['entityId' => $account->entityId, 'accountId' => $account->id];
        }

        // Roots in the shown order, children by code.
        $children = [];
        foreach ($nodes as $k => $n) {
            $children[$n->parent ?? ''][] = $k;
        }
        $order = array_flip(array_keys(self::ROOTS));
        $codes = $scope->entities->pluck('code', 'id');

        $rows = [];
        $walk = function (string $parent) use (&$walk, &$rows, $children, $nodes, $order, $columns, $codes): void {
            $keys = $children[$parent] ?? [];
            usort($keys, fn (string $a, string $b) => [$order[$nodes[$a]->root] ?? 9, $nodes[$a]->code] <=> [$order[$nodes[$b]->root] ?? 9, $nodes[$b]->code]);
            foreach ($keys as $k) {
                $n = $nodes[$k];
                // Credit-side sections read positive, the others as money out.
                $flip = ! (self::ROOTS[$n->root] ?? true);
                $show = fn (BigDecimal $v): string => Money::str($flip ? $v->negated() : $v);
                $cells = [];
                foreach ($columns as $c) {
                    $cells[$c] = $show($n->columns[$c] ?? BigDecimal::zero());
                }
                $rows[] = [
                    'key' => $k,
                    'code' => $n->code,
                    'name' => $n->name,
                    'root' => $n->root,
                    'parent' => $n->parent,
                    'depth' => $n->depth,
                    'hasChildren' => isset($children[$k]),
                    'total' => $show($n->total),
                    'columns' => $cells,
                    'entries' => $n->entries,
                    'links' => array_values(array_map(fn (array $l) => [...$l, 'entity' => (string) ($codes[$l['entityId']] ?? '')], $n->links)),
                ];
                $walk($k);
            }
        };
        $walk('');

        return [
            'columns' => array_map(fn (string $c) => ['key' => $c, 'label' => $c], $columns),
            'granularity' => $byYear ? 'year' : 'month',
            'rows' => $rows,
            'currency' => $scope->currency,
            'missingRates' => array_values(array_unique($missing)),
            'rates' => $this->report->ratesUsed(),
        ];
    }

    /** @return list<string> YYYY-MM of every month in the period */
    private function months(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        for ($m = $from->startOfMonth(); $m->lte($to); $m = $m->addMonth()) {
            $out[] = $m->format('Y-m');
        }

        return $out;
    }
}
