<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\InstallController;
use App\Http\Middleware\DemoGuard;
use App\Http\Middleware\EnsureModuleIsOn;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepNothingInBrowser;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TagAuditContext;
use App\Ledger\LedgerException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Outside the web group: no session, cookies or CSRF for monitors and
        // for what a browser fetches to install the app.
        then: function (): void {
            Route::get('/health', HealthController::class)->name('health');
            Route::get('/manifest.webmanifest', [InstallController::class, 'manifest'])->name('manifest');
            Route::get('/service-worker.js', [InstallController::class, 'worker'])->name('service-worker');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind a reverse proxy (Caddy/Traefik/load balancer) set TRUSTED_PROXIES
        // (e.g. "*" or a CIDR list) so client IPs and https are detected. Read
        // from the real environment, which also works with a cached config.
        if ($proxies = getenv('TRUSTED_PROXIES') ?: null) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', KeepNothingInBrowser::COOKIE]);

        $middleware->alias(['audit' => TagAuditContext::class, 'module' => EnsureModuleIsOn::class]);
        $middleware->web(prepend: [KeepNothingInBrowser::class, TagAuditContext::class.':web']);
        $middleware->api(prepend: [TagAuditContext::class.':api']);

        $middleware->web(append: [
            EnsureUserIsActive::class,
            SetLocale::class,
            DemoGuard::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Report unhandled exceptions to Sentry; a no-op until SENTRY_LARAVEL_DSN is set.
        Integration::handles($exceptions);

        // Ledger rules refused something: a field error, like a validation error.
        $exceptions->render(fn (LedgerException $e, Request $request) => $request->is('api/*')
            ? response()->json(['message' => $e->getMessage(), 'errors' => [$e->field => [$e->getMessage()]]], 422)
            : null);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
