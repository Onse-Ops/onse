<?php

namespace App\Auth;

/**
 * Single place that answers "which login methods are on?".
 */
final class AuthSettings
{
    public static function ssoEnabled(): bool
    {
        return (bool) config('onse.authentik.enabled')
            && filled(config('services.authentik.base_url'))
            && filled(config('services.authentik.client_id'))
            && filled(config('services.authentik.client_secret'));
    }

    public static function localEnabled(): bool
    {
        // Never lock everyone out: without SSO, local login stays on.
        return (bool) config('onse.auth.local_enabled') || ! self::ssoEnabled();
    }

    /** @return list<string> */
    public static function breakGlassEmails(): array
    {
        return config('onse.auth.break_glass_emails', []);
    }

    /**
     * Whether this email may sign in with a password (or passkey).
     */
    public static function localAllowedFor(?string $email): bool
    {
        if (self::localEnabled()) {
            return true;
        }

        return $email !== null && in_array(mb_strtolower(trim($email)), self::breakGlassEmails(), true);
    }

    /**
     * Whether the password form exists at all (normally, or break-glass).
     */
    public static function localOffered(): bool
    {
        return self::localEnabled() || self::breakGlassEmails() !== [];
    }
}
