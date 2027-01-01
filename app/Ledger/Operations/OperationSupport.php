<?php

namespace App\Ledger\Operations;

use App\Enums\AccountType;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Shared helpers for the operational forms.
 */
final class OperationSupport
{
    /**
     * Explicit rates (functional units per unit) above 10^12 are typos: even
     * 1 BTC is worth well under that in any currency.
     */
    private const MAX_RATE_DIGITS = 12;

    public function __construct(private readonly ExchangeRates $rates) {}

    /**
     * Rate from $currency to the entity's functional currency: the user's
     * override when given, else the stored rate for the date.
     */
    public function rate(string $currency, Entity $entity, CarbonImmutable $date, mixed $override = null, string $field = 'rate'): BigDecimal
    {
        if ($currency === $entity->functional_currency) {
            return BigDecimal::one();
        }

        if (filled($override)) {
            $rate = $this->parse($override, $field);
            if (Money::overflows($rate, self::MAX_RATE_DIGITS)) {
                throw new LedgerException(__('The exchange rate is too large.'), $field);
            }
            // Stored with 18 decimals; a rate that rounds to zero is refused below.
            if ($rate->getScale() > Money::SCALE) {
                $rate = $rate->toScale(Money::SCALE, RoundingMode::HalfUp);
            }
            if (! $rate->isPositive()) {
                throw new LedgerException(__('The exchange rate must be greater than zero.'), $field);
            }

            return $rate;
        }

        try {
            return $this->rates->rate($currency, $entity->functional_currency, $date);
        } catch (MissingRateException $e) {
            // Offer to quote it against what people think in: the reporting
            // currency, the books' currency, then the usual dollars and euros.
            $bases = array_values(array_unique(array_diff([Settings::reportingCurrency(), $entity->functional_currency, 'USD', 'USDT', 'EUR'], [$e->currency])));

            throw new LedgerException($e->getMessage(), $field, $e->currency !== null && $e->date !== null ? ['currency' => $e->currency, 'date' => $e->date, 'bases' => $bases] : null);
        }
    }

    /**
     * Parse a typed number. One decimal separator (dot or comma) is allowed;
     * thousands separators are refused rather than guessed ("1,000" could be
     * one thousand or one). Numbers with more than 20 integer digits do not
     * fit the ledger's columns and are refused.
     */
    public function decimal(mixed $value, string $field): BigDecimal
    {
        $number = $this->parse($value, $field);

        if (Money::overflows($number)) {
            throw new LedgerException(__('The amount is too large.'), $field);
        }

        return $number;
    }

    private function parse(mixed $value, string $field): BigDecimal
    {
        $text = is_string($value) ? str_replace([' ', "\u{00A0}"], '', trim($value)) : (string) $value;

        // "1,000" is ambiguous (one thousand, or 1.000?): ask for a dot. A
        // leading "0," cannot be a thousands separator ("0,925" is 0.925).
        if (! preg_match('/^-?\d+([.,]\d+)?$/', $text) || preg_match('/^-?[1-9]\d*,\d{3}$/', $text)) {
            throw new LedgerException(__('Enter a number without thousands separators, e.g. 1250.50.'), $field);
        }

        try {
            return BigDecimal::of(str_replace(',', '.', $text));
        } catch (MathException) {
            throw new LedgerException(__('Enter a valid number.'), $field);
        }
    }

    /** A signed amount within the currency's precision (opening balances). */
    public function amount(mixed $value, string $field, string $currency): BigDecimal
    {
        $amount = $this->decimal($value, $field);

        if ($amount->getScale() > Currency::decimalsOf($currency)) {
            throw new LedgerException(__(':currency allows at most :n decimals.', ['currency' => $currency, 'n' => Currency::decimalsOf($currency)]), $field);
        }

        return $amount;
    }

    public function positiveAmount(mixed $value, string $field, string $currency): BigDecimal
    {
        $amount = $this->decimal($value, $field);

        if (! $amount->isPositive()) {
            throw new LedgerException(__('The amount must be greater than zero.'), $field);
        }
        if ($amount->getScale() > Currency::decimalsOf($currency)) {
            throw new LedgerException(__(':currency allows at most :n decimals.', ['currency' => $currency, 'n' => Currency::decimalsOf($currency)]), $field);
        }

        return $amount;
    }

    public function moneyAccount(mixed $id, Entity $entity, string $field): MoneyAccount
    {
        $account = MoneyAccount::query()->with('glAccount')->whereKey((int) $id)->where('entity_id', $entity->id)->first();

        if ($account === null) {
            throw new LedgerException(__('Choose an account of :entity.', ['entity' => $entity->code]), $field);
        }
        if ($account->archived_at !== null) {
            throw new LedgerException(__('This account is archived.'), $field);
        }

        return $account;
    }

    /** $refunds: money in may also go back to the spending category it came from. */
    public function category(mixed $id, Entity $entity, AccountType $type, string $field = 'category_id', bool $refunds = false): GlAccount
    {
        $account = GlAccount::query()->categories($type, $refunds)->where('entity_id', $entity->id)->whereKey((int) $id)->first();

        if ($account === null) {
            throw new LedgerException($type === AccountType::Expense ? __('Choose an expense category.') : __('Choose an income category.'), $field);
        }

        return $account;
    }

    /**
     * The line that absorbs a functional-currency difference (exchange or
     * rounding) on the FX gain/loss account. $difference > 0 needs a debit.
     */
    public function fxLine(Entity $entity, BigDecimal $difference, string $description): ?LineInput
    {
        if ($difference->isZero()) {
            return null;
        }

        $abs = $difference->abs();

        return new LineInput(
            account: ChartOfAccounts::system($entity, 'fx_gain_loss'),
            debit: $difference->isPositive(),
            currency: $entity->functional_currency,
            amount: $abs,
            rate: BigDecimal::one(),
            description: $description,
            functional: $abs,
        );
    }

    public function functional(BigDecimal $amount, BigDecimal $rate, Entity $entity): BigDecimal
    {
        return Money::convert($amount, $rate, $entity->functional_currency);
    }
}
