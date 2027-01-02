<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use App\Auth\AuthSettings;
use App\Enums\SystemRole;
use App\Http\Responses\LogoutResponse;
use App\Models\User;
use App\Modules\Edition;
use Database\Seeders\DemoData;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Passkey sign-in skips authenticateUsing, so apply the same rules.
        Passkeys::authorizeLoginUsing(fn (Request $request, PasskeyUser $user): bool => $user instanceof User
            && $user->is_active
            && ! $user->isIntegration()
            && AuthSettings::localAllowedFor($user->email));

        Fortify::authenticateUsing(function (Request $request): ?User {
            $email = mb_strtolower(trim((string) $request->input(Fortify::username())));

            if (! AuthSettings::localAllowedFor($email)) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('Password sign-in is disabled. Use single sign-on.'),
                ]);
            }

            // Integration service users never sign in.
            $user = User::query()->humans()->where('email', $email)->first();

            if (! $user || ! $user->hasLocalPassword() || ! Hash::check((string) $request->input('password'), $user->password)) {
                return null;
            }

            if (! $user->is_active) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('Your account is deactivated. Contact an administrator.'),
                ]);
            }

            return $user;
        });
    }

    /**
     * A demo instance lists its shared accounts so visitors sign in with one click.
     *
     * @return list<array{email: string, password: string, role: string}>
     */
    private static function demoAccounts(): array
    {
        $accounts = [];
        $owner = (string) config('onse.admin.email');
        $ownerPassword = (string) config('onse.admin.password');
        if ($owner !== '' && $ownerPassword !== '') {
            $accounts[] = ['email' => $owner, 'password' => $ownerPassword, 'role' => __(SystemRole::Owner->label())];
        }
        foreach (Edition::current()->demoData()::accounts() as ['email' => $email, 'role' => $role]) {
            $accounts[] = ['email' => $email, 'password' => DemoData::PASSWORD, 'role' => __($role->label())];
        }

        return $accounts;
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(function (Request $request) {
            // However the session ended: the pages before it can't be read any more.
            Inertia::clearHistory();

            return Inertia::render('auth/login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords()) && ! config('onse.demo'),
                'status' => $request->session()->get('status'),
                'error' => $request->session()->get('error'),
                // Password form: shown normally, or behind ?local=1 for break-glass.
                'localLogin' => AuthSettings::localEnabled()
                    ? 'enabled'
                    : (AuthSettings::localOffered() ? 'break_glass' : 'disabled'),
                'demoAccounts' => config('onse.demo') ? self::demoAccounts() : null,
                'sso' => AuthSettings::ssoEnabled() ? [
                    'label' => config('onse.authentik.label'),
                    'url' => route('auth.authentik.redirect'),
                ] : null,
            ]);
        });

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }
}
