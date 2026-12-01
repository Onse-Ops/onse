<?php

namespace App\Ledger\Fx;

use App\Enums\Permission;
use App\Ledger\Money;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Support\ItemValidator;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves a manual exchange rate (MCP tool, REST API): how many units of the
 * currency one unit of `base` buys (default EUR, in which rates are stored;
 * e.g. RUB per USDT as an exchange quotes it).
 * Manual rates are never overwritten by the daily feeds; holding-wide, so
 * they need finance.post for all entities.
 */
final class ManualRates
{
    /**
     * @param  array<string, mixed>  $item  date, currency, per_eur, base?
     * @return array{currency: string, date: string}
     */
    public function save(array $item, User $user): array
    {
        Gate::forUser($user)->authorize(Permission::FinancePost->value);
        $perEur = $item['per_eur'] ?? null;
        if (is_string($perEur)) {
            // "90,5" and "1 234,5" read as numbers.
            $perEur = str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim($perEur));
        }
        $base = is_string($item['base'] ?? null) && trim($item['base']) !== '' ? mb_strtoupper(trim($item['base'])) : null;
        $data = ItemValidator::validate([...$item, 'per_eur' => $perEur, 'base' => $base, 'currency_code' => mb_strtoupper((string) (is_scalar($item['currency'] ?? null) ? $item['currency'] : ''))], [
            'date' => ['required', 'date_format:Y-m-d'],
            'currency_code' => ['required', Rule::exists('currencies', 'code'), Rule::notIn(['EUR'])],
            // No max:64 here: next to `numeric` it would cap the value, not the length.
            'per_eur' => ['required', 'string', 'numeric', 'gt:0', 'lte:'.ExchangeRates::MAX_PER_EUR],
            'base' => ['nullable', Rule::exists('currencies', 'code'), 'different:currency_code'],
        ]);
        $eurValue = ExchangeRates::eurValueFromPerEur((string) $data['per_eur']);
        $base = $data['base'] ?? 'EUR';
        if ($eurValue !== null && $base !== 'EUR') {
            // 1 base = r units → 1 unit = (EUR value of base) / r.
            try {
                $eurValue = app(ExchangeRates::class)->eurValue($base, $data['date'])->multipliedBy($eurValue)->toScale(Money::SCALE, RoundingMode::HalfUp);
            } catch (MissingRateException) {
                throw ValidationException::withMessages(['base' => __('No :base rate for :date either. Quote it against another currency.', ['base' => $base, 'date' => $data['date']])]);
            }
            $eurValue = $eurValue->isZero() ? null : $eurValue;
        }
        if ($eurValue === null) {
            throw ValidationException::withMessages(['per_eur' => __('This rate is out of range.')]);
        }
        $rate = ExchangeRate::query()->where('currency_code', $data['currency_code'])->whereDate('date', $data['date'])->first()
            ?? new ExchangeRate(['currency_code' => $data['currency_code'], 'date' => $data['date']]);
        $rate->fill(['eur_value' => Money::str($eurValue), 'source' => 'manual', 'created_by' => $user->id])->save();
        app(ExchangeRates::class)->flush();

        return ['currency' => $data['currency_code'], 'date' => $data['date']];
    }
}
