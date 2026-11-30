<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Context;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * After a local logout, also end the Authentik session (RP-initiated logout)
 * when the user signed in through SSO and a logout URL is configured.
 */
class LogoutResponse implements LogoutResponseContract
{
    public function toResponse($request): Response
    {
        $logoutUrl = config('onse.authentik.logout_url');

        if (filled($logoutUrl) && Context::getHidden('sso_logout')) {
            return Inertia::location($logoutUrl);
        }

        return $request->wantsJson() ? response()->json([], 204) : redirect('/');
    }
}
