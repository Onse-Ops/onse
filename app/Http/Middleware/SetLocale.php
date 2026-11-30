<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locale: the signed-in user's preference, else the browser's, else default.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supported = Locales::supported();
        $user = $request->user();

        $locale = $user instanceof User && in_array($user->locale, $supported, true)
            ? $user->locale
            : ($request->getPreferredLanguage($supported) ?? config('app.locale'));

        app()->setLocale($locale);
        // Relative dates ("2 hours ago") follow the interface language too.
        Date::setLocale($locale);

        return $next($request);
    }
}
