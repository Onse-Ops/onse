<?php

namespace App\Pnl;

use App\Ledger\Money;
use Brick\Math\BigDecimal;

/**
 * Income, costs and the result of a statement (PnlReport::statement), for
 * summaries: revenue − costs = net. Amounts not mapped to a line count by
 * their sign; a line below the result (a change in value) is not in the net,
 * so it is left out.
 */
final readonly class PnlTotals
{
    private function __construct(public string $revenue, public string $costs, public string $net, public ?string $budgetNet, public bool $unmapped) {}

    /** @param  array{rows: list<array<string, mixed>>, ...}  $statement */
    public static function of(array $statement): self
    {
        $rows = collect($statement['rows'])->values();
        $result = $rows->where('kind', 'subtotal')->keys()->last();
        $lines = ($result === null ? $rows : $rows->take($result))->where('kind', 'line');
        $sum = fn (string $type) => $lines->where('type', $type)->where('code', '!=', PnlReport::UNMAPPED)
            ->reduce(fn (BigDecimal $c, array $r) => $c->plus((string) $r['actual']), BigDecimal::zero());
        $revenue = $sum('revenue');
        $costs = $sum('expense');
        // The unmapped row is a contribution (income +, cost −).
        $unmapped = BigDecimal::of((string) ($lines->firstWhere('code', PnlReport::UNMAPPED)['actual'] ?? '0'));
        if ($unmapped->isPositive()) {
            $revenue = $revenue->plus($unmapped);
        } else {
            $costs = $costs->minus($unmapped);
        }
        $net = $result === null ? null : $rows[$result];

        return new self(Money::str($revenue), Money::str($costs), (string) ($net['actual'] ?? '0'), $net['budget'] ?? null, ! $unmapped->isZero());
    }
}
