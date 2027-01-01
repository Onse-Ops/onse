<?php

namespace App\Providers;

use App\Audit\ActivityRecord;
use App\Audit\AuditTagger;
use App\Authorization\GateRegistrar;
use App\Compliance\Parties;
use App\Ledger\Fx\CoinGeckoRates;
use App\Ledger\Fx\EcbRates;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\FetchExchangeRates;
use App\Ledger\Fx\NbuRates;
use App\Listeners\RecordSecurityEvent;
use App\Modules\Edition;
use App\Modules\Modules;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use SocialiteProviders\Authentik\AuthentikExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;
use Spatie\Activitylog\Actions\LogActivityAction;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One rate cache per request / job.
        $this->app->scoped(ExchangeRates::class);
        $this->app->scoped(Parties::class);
        // Which modules are on: read once per request / job.
        $this->app->scoped(Modules::class);

        $this->app->bind(FetchExchangeRates::class, fn () => new FetchExchangeRates([
            new EcbRates,
            new NbuRates,
            new CoinGeckoRates,
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Texts the edition says differently: read after lang/*.json, so they win.
        if (($wording = Edition::current()->wording()) !== null) {
            $this->app->make('translator')->addPath($wording);
        }

        GateRegistrar::register();

        AboutCommand::add('Onse', fn (): array => ['Version' => config('onse.version')]);

        // Every activity: area, entity, request, channel and people concerned.
        LogActivityAction::beforeLogging(function ($activity) {
            if ($activity instanceof ActivityRecord) {
                app(AuditTagger::class)->tag($activity);
            }
        });

        // Names people type or import stay text in emails, never links.
        Markdown::withSecuredEncoding();

        Event::listen(SocialiteWasCalled::class, [AuthentikExtendSocialite::class, 'handle']);
        foreach (array_keys(RecordSecurityEvent::EVENTS) as $securityEvent) {
            Event::listen($securityEvent, [RecordSecurityEvent::class, 'handle']);
        }

        // Public signing links: per link + IP (the code itself also locks
        // after 5 wrong tries).
        $signKey = fn (Request $r): string => hash('sha256', (string) $r->route('token')).'|'.$r->ip();
        RateLimiter::for('sign-view', fn (Request $r) => Limit::perMinute(60)->by($signKey($r)));
        RateLimiter::for('sign-code', fn (Request $r) => Limit::perMinutes(10, 5)->by($signKey($r)));
        RateLimiter::for('sign-submit', fn (Request $r) => Limit::perMinutes(10, 10)->by($signKey($r)));

        // REST API: per integration token.
        RateLimiter::for('integration-api', fn (Request $r) => Limit::perMinute(300)->by('integration:'.($r->user()?->getAuthIdentifier() ?? $r->ip())));

        // Behind a TLS-terminating proxy, still generate https URLs.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
