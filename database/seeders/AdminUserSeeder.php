<?php

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\Locales;
use Illuminate\Database\Seeder;

/**
 * Bootstraps the owner from ADMIN_EMAIL, only while there is no active owner.
 * It runs on every start, so otherwise an owner who changed their email would
 * find the former address back as a second owner, with the password from the
 * settings file. With ADMIN_PASSWORD unset the account has no password: sign
 * in via Authentik (linked by verified email) or a password-reset link.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = mb_strtolower(trim((string) config('onse.admin.email')));

        if ($email === '' || User::query()->owners()->where('is_active', true)->exists()) {
            return;
        }

        $user = User::query()->firstOrNew(['email' => $email]);

        if (! $user->exists) {
            $user->fill(['name' => config('onse.admin.name'), 'is_active' => true]);
            $user->email_verified_at = now();
            $locale = (string) config('app.locale');
            $user->locale = in_array($locale, Locales::supported(), true) ? $locale : 'en';

            if (filled(config('onse.admin.password'))) {
                $user->password = config('onse.admin.password');
            }

            $user->save();
        }

        $user->assignRole(SystemRole::Owner);
    }
}
