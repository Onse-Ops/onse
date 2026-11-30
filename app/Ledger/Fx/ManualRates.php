<?php

namespace App\Ledger\Fx;

use App\Enums\Permission;
use App\Ledger\Money;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Support\ItemValidator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saves a manual exchange rate quoted per 1 EUR (MCP tool, REST API).
 * Manual rates are never overwritten by the daily feeds; holding-wide, so
 * they need finance.post for all entities.
 */
final class ManualRates
{
    /**
     * @param  array<string, mixed>  $item  date, currency, per_eur
     * @return array{currency: string, date: string}
     */
    public function save(array $item, User $user): array
    {
        Gate::forUser($user)->authorize(Permission::FinancePost->value);
        $data = ItemValidator::validate([...$item, 'currency_code' => mb_strtoupper((string) (is_scalar($item['currency'] ?? null) ? $item['currency'] : ''))], [
            'date' => ['required', 'date_format:Y-m-d'],
            'currency_code' => ['required', Rule::exists('currencies', 'code'), Rule::notIn(['EUR'])],
            // No max:64 here: next to `numeric` it would cap the value, not the length.
            'per_eur' => ['required', 'string', 'numeric', 'gt:0', 'lte:'.ExchangeRates::MAX_PER_EUR],
        ]);
        $eurValue = ExchangeRates::eurValueFromPerEur((string) $data['per_eur']);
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
