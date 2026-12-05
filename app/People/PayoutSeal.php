<?php

namespace App\People;

/**
 * A keyed fingerprint (HMAC) of a person's payout details, bound to that
 * person. The details are encrypted, so they can't be edited in the database
 * without the key — but a whole encrypted value could be copied from one
 * person's row to another's. The seal is written only by the app (whenever it
 * saves the details), so a value moved or changed outside the app no longer
 * matches and payroll refuses to use it.
 *
 * Key: PAYOUT_SEAL_KEY, else derived from APP_KEY.
 */
final class PayoutSeal
{
    public const FIELDS = ['iban', 'bank_name', 'crypto_address', 'crypto_network'];

    /** @param  array<string, mixed>|null  $details */
    public static function sign(int $personId, ?array $details): ?string
    {
        if ($details === null) {
            return null;
        }

        $canonical = ['v' => 1, 'person' => $personId];
        foreach (self::FIELDS as $field) {
            $value = $details[$field] ?? null;
            $canonical[$field] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        return hash_hmac('sha256', (string) json_encode($canonical), self::key());
    }

    /**
     * Do these details belong to this person as the app saved them?
     * No details and no seal is fine (nothing to protect).
     *
     * @param  array<string, mixed>|null  $details
     */
    public static function valid(int $personId, ?array $details, ?string $seal): bool
    {
        if ($details === null) {
            return $seal === null;
        }

        return $seal !== null && hash_equals((string) self::sign($personId, $details), $seal);
    }

    /** "TQ7fAb…9xK2": enough to read back over the phone. */
    public static function short(string $value): string
    {
        $value = str_replace(' ', '', $value);

        return mb_strlen($value) <= 12 ? $value : mb_substr($value, 0, 6).'…'.mb_substr($value, -4);
    }

    private static function key(): string
    {
        $key = config('onse.payout_seal_key');

        return is_string($key) && $key !== ''
            ? $key
            : hash_hmac('sha256', 'onse-payout-seal', (string) config('app.key'));
    }
}
