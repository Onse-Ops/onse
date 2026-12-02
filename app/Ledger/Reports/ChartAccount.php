<?php

namespace App\Ledger\Reports;

use Illuminate\Support\Collection;

/** One account of the chart as the overview reports see it. */
final readonly class ChartAccount
{
    /** @param list<int> $path ids from the root header down to this account */
    public function __construct(
        public int $id,
        public int $entityId,
        public string $code,
        public string $name,
        public string $type,
        public ?string $systemKey,
        /** Intercompany: itself, by counterpart, or under an intercompany header. */
        public bool $ic,
        /** The money-account type when this is a money account's GL account. */
        public ?string $moneyType,
        public ?string $moneyName,
        /** The person a personal money account belongs to. */
        public ?string $person,
        public array $path,
    ) {}

    /**
     * Whether this account or a header above it has one of the codes.
     *
     * @param  list<string>  $codes
     * @param  Collection<int, ChartAccount>  $chart
     */
    public function under(array $codes, Collection $chart): bool
    {
        foreach ($this->path as $id) {
            if (in_array($chart->get($id)?->code, $codes, true)) {
                return true;
            }
        }

        return false;
    }

    /** The category right below the root header (or the account itself). */
    public function topId(): int
    {
        return $this->path[min(1, count($this->path) - 1)];
    }
}
