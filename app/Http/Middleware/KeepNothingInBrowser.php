<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nothing of the books stays in a browser after signing out: pages and files
 * are not written to its cache, and the page data Inertia keeps in the browser
 * history is encrypted with a key that goes away on signing out.
 */
class KeepNothingInBrowser
{
    /**
     * Set by the page where the browser can encrypt, as a `Secure` cookie, so
     * it arrives only over https, whatever a proxy in front says. Over plain
     * http Inertia's encryption fails and with it every navigation.
     */
    public const COOKIE = 'can_encrypt';

    public function handle(Request $request, Closure $next): Response
    {
        Inertia::encryptHistory($request->cookie(self::COOKIE) === '1');

        $response = $next($request);

        // A controller that says how long to keep something (logos) decides.
        if (! $response->headers->hasCacheControlDirective('max-age')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
