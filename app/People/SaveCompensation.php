<?php

namespace App\People;

use App\Enums\CompensationPeriod;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\User;
use App\Payroll\CompensationUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Add or change a pay record of an engagement (pay form, assistant): periods
 * of one engagement never overlap, and what payroll was calculated from stays
 * (CompensationUsage). Serialised with payroll approval on the engagement row.
 */
final class SaveCompensation
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'period' => ['required', Rule::enum(CompensationPeriod::class)],
            'is_gross' => ['required', 'boolean'],
            'payout_method' => ['required', Rule::in(['bank', 'crypto'])],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @param array<string, mixed> $data validated with rules() */
    public function handle(Engagement $engagement, array $data, User $user, ?Compensation $compensation = null): Compensation
    {
        return DB::transaction(function () use ($engagement, $data, $user, $compensation) {
            // Locked against a payroll being approved meanwhile.
            CompensationUsage::lock($engagement->id);
            $compensation?->refresh();

            // One pay record per currency at a time: split pay (part USDT,
            // part RUB) is one record per currency, each paid on its own
            // payroll line; periods in the same currency may not overlap.
            $to = $data['effective_to'] ?? '9999-12-31';
            $overlap = $engagement->compensations()->getQuery()->reorder()
                ->when($compensation, fn ($q) => $q->whereKeyNot($compensation->id))
                ->where('currency_code', $data['currency_code'])
                ->whereDate('effective_from', '<=', $to)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $data['effective_from']))
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['effective_from' => __('This overlaps another :currency pay period. End the current one first.', ['currency' => $data['currency_code']])]);
            }

            if ($compensation === null) {
                return $engagement->compensations()->create([...$data, 'created_by' => $user->id]);
            }

            CompensationUsage::assertUpdatable($compensation, $data);
            $compensation->update($data);

            return $compensation;
        });
    }
}
