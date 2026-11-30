<?php

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Bootstraps the first owner from ADMIN_EMAIL. Runs on every deploy, so it
 * only grants owner when the account is new or when no owner exists at all —
 * an owner role removed in the app is not silently re-granted. With
 * ADMIN_PASSWORD unset the account has no password: sign in via Authentik
 * (linked by verified email) or a password-reset link.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = mb_strtolower(trim((string) config('onse.admin.email')));

        if ($email === '') {
            return;
        }

        $user = User::query()->firstOrNew(['email' => $email]);
        $isNew = ! $user->exists;

        if ($isNew) {
            $user->fill(['name' => config('onse.admin.name'), 'is_active' => true]);
            $user->email_verified_at = now();

            if (filled(config('onse.admin.password'))) {
                $user->password = config('onse.admin.password');
            }

            $user->save();
        }

        if ($isNew || ! User::query()->owners()->exists()) {
            $user->assignRole(SystemRole::Owner);
        }
    }
}
