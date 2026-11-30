<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Typed accessors for application settings stored in `settings`.
 */
final class Settings
{
    public const REPORTING_CURRENCY = 'reporting_currency';

    public static function get(string $key, mixed $default = null): mixed
    {
        return Setting::query()->whereKey($key)->value('value') ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /** Currency every consolidated figure is shown in. */
    public static function reportingCurrency(): string
    {
        $value = self::get(self::REPORTING_CURRENCY);

        return is_string($value) && $value !== '' ? $value : 'EUR';
    }
}
