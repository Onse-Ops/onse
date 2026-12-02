<?php

namespace App\Ledger\Reports;

use App\Ledger\Money;
use Brick\Math\BigDecimal;

/** One direction (in or out) of the unbooked movements in {@see Unbooked}. */
final class UnbookedMovements
{
    public int $wallet = 0;

    public int $bank = 0;

    public BigDecimal $total;

    /** False when an amount had no exchange rate (left out of the total). */
    public bool $complete = true;

    /** @var array<string, BigDecimal> amounts as they moved, by currency */
    public array $currencies = [];

    public function __construct()
    {
        $this->total = BigDecimal::zero();
    }

    public function add(bool $fromWallet, BigDecimal $amount, string $currency, ?BigDecimal $converted): void
    {
        $fromWallet ? $this->wallet++ : $this->bank++;
        $this->currencies[$currency] = ($this->currencies[$currency] ?? BigDecimal::zero())->plus($amount);
        if ($converted === null) {
            $this->complete = false;
        } else {
            $this->total = $this->total->plus($converted);
        }
    }

    /** @return array{count: int, wallet: int, bank: int, total: string, complete: bool, currencies: list<array{currency: string, amount: string}>} */
    public function toArray(): array
    {
        ksort($this->currencies);
        $currencies = [];
        foreach ($this->currencies as $currency => $amount) {
            $currencies[] = ['currency' => (string) $currency, 'amount' => Money::str($amount)];
        }

        return [
            'count' => $this->wallet + $this->bank,
            'wallet' => $this->wallet,
            'bank' => $this->bank,
            'total' => Money::str($this->total),
            'complete' => $this->complete,
            'currencies' => $currencies,
        ];
    }
}
