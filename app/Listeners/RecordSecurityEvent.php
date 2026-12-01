<?php

namespace App\Listeners;

use App\Audit\Audit;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/** Account security changes go to the activity log (area auth). */
class RecordSecurityEvent
{
    public const EVENTS = [
        TwoFactorAuthenticationConfirmed::class => 'two_factor_enabled',
        TwoFactorAuthenticationDisabled::class => 'two_factor_disabled',
        RecoveryCodesGenerated::class => 'recovery_codes_regenerated',
        PasskeyRegistered::class => 'passkey_added',
        PasskeyDeleted::class => 'passkey_removed',
        PasswordReset::class => 'password_reset',
    ];

    public function handle(object $event): void
    {
        $user = $event->user ?? null;
        if (! $user instanceof User || ! isset(self::EVENTS[$event::class])) {
            return;
        }

        Audit::log(self::EVENTS[$event::class], $user, by: $user);
    }
}
