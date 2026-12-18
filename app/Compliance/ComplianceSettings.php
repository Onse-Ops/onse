<?php

namespace App\Compliance;

use App\Enums\ComplianceRequirement;
use App\Support\Settings;

/**
 * Holding-wide compliance rules (Settings → Compliance): who counts as a
 * beneficial owner and what each role must provide.
 */
final class ComplianceSettings
{
    public const KEY = 'compliance';

    public const OFFICER = 'officer';

    public const OWNER = 'owner';

    /** Defaults: the usual EU AML picture. */
    private const DEFAULTS = [
        'ubo_threshold' => 25,
        'address_max_age_months' => 3,
        'directors_manage' => true,
        self::OFFICER => ['identity', 'proof_of_address'],
        self::OWNER => ['identity', 'proof_of_address', 'source_of_funds'],
    ];

    /** @return array{ubo_threshold: int, address_max_age_months: int|null, directors_manage: bool, officer: list<string>, owner: list<string>} */
    public static function all(): array
    {
        $stored = Settings::get(self::KEY);
        $stored = is_array($stored) ? $stored : [];

        $threshold = $stored['ubo_threshold'] ?? null;
        $age = array_key_exists('address_max_age_months', $stored) ? $stored['address_max_age_months'] : self::DEFAULTS['address_max_age_months'];

        return [
            'ubo_threshold' => is_int($threshold) && $threshold >= 1 && $threshold <= 100 ? $threshold : self::DEFAULTS['ubo_threshold'],
            'address_max_age_months' => is_int($age) && $age >= 1 && $age <= 36 ? $age : null,
            'directors_manage' => ($stored['directors_manage'] ?? self::DEFAULTS['directors_manage']) === true,
            self::OFFICER => self::keys($stored[self::OFFICER] ?? self::DEFAULTS[self::OFFICER]),
            self::OWNER => self::keys($stored[self::OWNER] ?? self::DEFAULTS[self::OWNER]),
        ];
    }

    /** @param array{ubo_threshold: int, address_max_age_months: int|null, directors_manage: bool, officer: list<string>, owner: list<string>} $values */
    public static function save(array $values): void
    {
        Settings::set(self::KEY, [
            'ubo_threshold' => $values['ubo_threshold'],
            'address_max_age_months' => $values['address_max_age_months'],
            'directors_manage' => $values['directors_manage'],
            self::OFFICER => self::keys($values[self::OFFICER]),
            self::OWNER => self::keys($values[self::OWNER]),
        ]);
    }

    /** Active directors handle the compliance files of their company (UserAccess). */
    public static function directorsManage(): bool
    {
        return self::all()['directors_manage'];
    }

    /** A person holding at least this share (directly or through companies) is a beneficial owner. */
    public static function uboThreshold(): int
    {
        return self::all()['ubo_threshold'];
    }

    /** @return list<ComplianceRequirement> */
    public static function requirementsFor(string $role): array
    {
        $all = self::all();
        $keys = match ($role) {
            self::OFFICER => $all[self::OFFICER],
            self::OWNER => $all[self::OWNER],
            default => [],
        };

        return array_map(fn (string $k) => ComplianceRequirement::from($k), $keys);
    }

    /** Months a proof of address stays good for (from its issue date), null = until it expires. */
    public static function maxAgeMonths(ComplianceRequirement $requirement): ?int
    {
        return $requirement === ComplianceRequirement::ProofOfAddress ? self::all()['address_max_age_months'] : null;
    }

    /**
     * Known keys only, in catalogue order, no duplicates.
     *
     * @return list<string>
     */
    private static function keys(mixed $keys): array
    {
        $keys = is_array($keys) ? $keys : [];

        return array_values(array_filter(
            array_map(fn (ComplianceRequirement $r) => $r->value, ComplianceRequirement::cases()),
            fn (string $k) => in_array($k, $keys, true),
        ));
    }
}
