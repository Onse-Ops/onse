<?php

namespace App\Ledger\Reports;

use Brick\Math\BigDecimal;

/** A row of the category tree while it is being summed. */
final class CategoryNode
{
    public BigDecimal $total;

    /** @var array<string, BigDecimal> */
    public array $columns = [];

    public int $entries = 0;

    /** @var array<int, array{entityId: int, accountId: int}> */
    public array $links = [];

    public function __construct(
        public readonly string $key,
        public readonly string $code,
        public readonly string $name,
        public readonly string $root,
        public readonly ?string $parent,
        public readonly int $depth,
    ) {
        $this->total = BigDecimal::zero();
    }

    public function add(string $column, BigDecimal $value, int $entries): void
    {
        $this->total = $this->total->plus($value);
        $this->columns[$column] = ($this->columns[$column] ?? BigDecimal::zero())->plus($value);
        $this->entries += $entries;
    }
}
