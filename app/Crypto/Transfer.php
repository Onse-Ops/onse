<?php

namespace App\Crypto;

use Carbon\CarbonImmutable;

/**
 * One movement of one asset, as a chain client reports it. `amount` and
 * `fee` are already scaled by the token decimals (decimal strings).
 */
final readonly class Transfer
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $hash,
        public int $logIndex,
        public ?int $block,
        public CarbonImmutable $at,
        public string $from,
        public string $to,
        public string $amount,
        /** Native-coin fee, when this wallet paid it (outgoing only). */
        public ?string $fee,
        /** Cursor to resume after this transfer (block or ms timestamp). */
        public int $cursor,
        public array $raw = [],
    ) {}
}
