<?php

namespace App\Crypto;

use App\Models\ExchangeRate;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dust: incoming transfers worth less than `crypto.dust_eur` at the latest
 * known rate — the tiny amounts sent to plant look-alike addresses in the
 * history (address poisoning). Not ours to book; ignored in one click.
 * A currency with no known rate is never dust.
 */
final class Dust
{
    /** @var array<string, BigDecimal>|null */
    private ?array $limits = null;

    /**
     * Per currency, the amount below which an incoming transfer is dust.
     *
     * @return array<string, BigDecimal>
     */
    public function limits(): array
    {
        if ($this->limits !== null) {
            return $this->limits;
        }

        $eur = BigDecimal::of((string) config('crypto.dust_eur'));
        $currencies = WalletTransaction::query()->pending()->where('direction', 'in')->distinct()->pluck('currency_code');

        $limits = [];
        foreach ($currencies as $currency) {
            $value = $currency === 'EUR'
                ? '1'
                : ExchangeRate::query()->where('currency_code', $currency)->orderByDesc('date')->value('eur_value');
            if ($value === null || ! BigDecimal::of((string) $value)->isPositive()) {
                continue;
            }
            $limits[(string) $currency] = $eur->dividedBy(BigDecimal::of((string) $value), 18, RoundingMode::Down);
        }

        return $this->limits = $limits;
    }

    public function is(WalletTransaction $tx): bool
    {
        $limit = $this->limits()[$tx->currency_code] ?? null;

        return $tx->direction === 'in' && $limit !== null && BigDecimal::of($tx->amount)->isLessThan($limit);
    }

    /**
     * Narrow a wallet-transaction query to dust.
     *
     * @param  Builder<WalletTransaction>  $query
     */
    public function scope(Builder $query): void
    {
        $limits = $this->limits();
        $query->where('direction', 'in')->where(function (Builder $q) use ($limits) {
            $q->whereRaw('1 = 0');
            foreach ($limits as $currency => $limit) {
                $q->orWhere(fn (Builder $c) => $c->where('currency_code', $currency)->where('amount', '<', (string) $limit));
            }
        });
    }
}
