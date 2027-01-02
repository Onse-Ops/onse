<?php

namespace App\Http\Controllers;

use App\Support\Locales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * What a browser needs to install Onse as an app (product/mobile.md §6).
 * Public and the same for everyone: nothing here may depend on who asks.
 */
class InstallController
{
    /** Same as the icon's background. */
    private const COLOUR = '#20251c';

    public function manifest(Request $request): JsonResponse
    {
        $this->speak($request);

        return response()->json([
            // Stays the same when the language (and so the address) changes.
            'id' => '/',
            'name' => self::name(),
            'short_name' => self::name(),
            'lang' => app()->getLocale(),
            'start_url' => '/dashboard',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => self::COLOUR,
            'theme_color' => self::COLOUR,
            'icons' => [
                ['src' => '/icons/app-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => '/icons/app-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                // The mark is well inside the circle a launcher may cut out.
                ['src' => '/icons/app-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
            'shortcuts' => [
                ['name' => __('Record an expense'), 'url' => route('finance.transactions.create', 'expense', false)],
                ['name' => __('Inbox'), 'url' => route('finance.bank-inbox.index', [], false)],
            ],
        ], headers: ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'no-cache'], options: JSON_UNESCAPED_SLASHES);
    }

    /**
     * The service worker. It carries the "no connection" page in itself and
     * stores nothing: a phone must not hold the books after signing out.
     */
    public function worker(Request $request): Response
    {
        $this->speak($request);
        $offline = view('offline', ['name' => self::name()])->render();

        return response()->view('service-worker', ['offline' => $offline], headers: [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
        ]);
    }

    private static function name(): string
    {
        $name = config('onse.name');

        return is_string($name) && $name !== '' ? $name : 'Onse';
    }

    /** These routes have no session: the page says in which language it is. */
    private function speak(Request $request): void
    {
        $lang = $request->query('lang');
        if (is_string($lang) && in_array($lang, Locales::supported(), true)) {
            app()->setLocale($lang);
        }
    }
}
