<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Auth\LoginWithAuthentik;
use App\Auth\AuthentikLoginException;
use App\Auth\AuthSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

class AuthentikController extends Controller
{
    public function redirect(): SymfonyRedirect
    {
        abort_unless(AuthSettings::ssoEnabled(), 404);

        return $this->provider()->redirect();
    }

    public function callback(Request $request, LoginWithAuthentik $login): RedirectResponse
    {
        abort_unless(AuthSettings::ssoEnabled(), 404);

        if ($request->filled('error')) {
            return $this->fail(__('Sign-in was cancelled or refused by the identity provider.'));
        }

        try {
            $identity = $this->provider()->user();
        } catch (Throwable $e) {
            Log::warning('Authentik callback failed', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return $this->fail(__('Could not complete sign-in with the identity provider. Please try again.'));
        }

        try {
            $user = $login->handle($identity);
        } catch (AuthentikLoginException $e) {
            activity('auth')->event('login_failed')
                ->withProperties(['method' => 'authentik', 'email' => $identity->getEmail(), 'reason' => $e->getMessage()])
                ->log('login_failed');

            return $this->fail($e->getMessage());
        }

        // Read by the Login event listener and by the logout response.
        Context::add('auth_method', 'authentik');
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth_method', 'authentik');

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function provider(): AbstractProvider
    {
        /** @var AbstractProvider $driver */
        $driver = Socialite::driver('authentik');

        return $driver->setScopes(config('onse.authentik.scopes'));
    }

    private function fail(string $message): RedirectResponse
    {
        return to_route('login')->with('error', $message);
    }
}
