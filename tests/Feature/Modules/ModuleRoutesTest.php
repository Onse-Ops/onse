<?php

namespace Tests\Feature\Modules;

use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModuleRoutesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Paths that are always on. Keep them narrow: a new screen must fail
     * here until someone decides which module it belongs to.
     */
    private const CORE = [
        '/', 'dashboard', 'setup*', 'current-entity', 'activity', 'health', 'up', 'manifest.webmanifest', 'service-worker.js', 'mcp', 'api/v1/*', 'admin/*',
        // Signing in and the account.
        'login', 'logout', 'forgot-password', 'reset-password*', 'two-factor-challenge', 'user/*', 'passkeys/*', 'auth/authentik/*', '.well-known/*', 'sanctum/*', 'email/*',
        'settings', 'settings/profile', 'settings/security', 'settings/password', 'settings/appearance', 'settings/install', 'settings/locale', 'settings/api-tokens*', 'settings/document-types*', 'settings/modules*',
        // Companies.
        'entities', 'entities/create', 'entities/{entity}', 'entities/{entity}/edit', 'entities/{entity}/logo', 'entities/{entity}/documents', 'entities/{entity}/notes',
        'entity-documents/*', 'entity-notes/*', 'entity-fields*',
        // Books.
        'finance/transactions', 'finance/transactions/new/{type}', 'finance/transactions/{entry}', 'finance/transactions/{entry}/edit', 'finance/transactions/{entry}/post',
        'finance/transactions/{entry}/reverse', 'finance/transactions/{entry}/description', 'finance/transactions/{entry}/attachments*', 'finance/drafts*', 'finance/reversals', 'finance/bank-inbox*', 'finance/money-accounts*', 'finance/categories*',
        'finance/counterparties*', 'finance/counterparty-documents*', 'finance/reports/statement', 'finance/reports/categories', 'finance/reports/funding', 'finance/reports/debts', 'finance/reports/net-worth', 'finance/forecast', 'finance/exchange-rates*', 'finance/fx-rate', 'finance/settings',
        'pnl', 'pnl/matrix', 'pnl/drill', 'pnl/export',
        // People directory and the portal.
        'persons', 'persons/create', 'persons/lookup', 'persons/{person}', 'persons/{person}/edit', 'persons/{person}/archive', 'persons/{person}/documents', 'person-documents/*',
        'me', 'me/profile', 'me/profile/complete',
    ];

    /** A parameterless page of each module. */
    private const PAGES = [
        'accounting' => 'pnl.structure',
        'structure' => 'holding.structure',
        'employment' => 'people.calendar',
        'payroll' => 'payroll.index',
        'agreements' => 'people.agreements.index',
        'compliance' => 'compliance.settings.edit',
        'equity' => 'equity.index',
        'budgets' => 'budgets.index',
        'commitments' => 'finance.commitments.index',
        'invoicing' => 'finance.invoices.index',
        'crypto' => 'finance.wallets.index',
    ];

    /** @return list<string> */
    private static function modulesOf(Route $route): array
    {
        return array_values(array_map(
            fn (string $m) => Str::after($m, 'module:'),
            array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'module:')),
        ));
    }

    public function test_every_route_belongs_to_one_module_or_is_core(): void
    {
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            $uri = $route->uri();
            if (Str::is(['_*', 'storage/*'], $uri)) {
                continue; // framework and development tools
            }
            $modules = self::modulesOf($route);
            $core = Str::is(self::CORE, $uri);
            $what = implode('|', $route->methods())." {$uri}";

            $this->assertTrue($core || $modules !== [], "{$what}: add a module: middleware, or list it as core here.");
            $this->assertFalse($core && $modules !== [], "{$what} is listed as core but has a module.");
            $this->assertLessThanOrEqual(1, count($modules), $what);
            foreach ($modules as $module) {
                $this->assertNotNull(Module::tryFrom($module), "{$what}: unknown module {$module}");
            }
        }
    }

    public function test_every_module_has_a_page_to_check(): void
    {
        $this->assertSame(array_map(fn (Module $m) => $m->value, Module::cases()), array_keys(self::PAGES));
        foreach (self::PAGES as $module => $name) {
            $this->assertSame([$module], self::modulesOf(Router::getRoutes()->getByName($name)));
        }
    }

    /** @return array<string, array{Module}> */
    public static function modules(): array
    {
        return array_column(array_map(fn (Module $m) => [$m->value, [$m]], Module::cases()), 1, 0);
    }

    #[DataProvider('modules')]
    public function test_pages_are_gone_for_owners_too_and_come_back(Module $module): void
    {
        $owner = $this->owner();
        $url = route(self::PAGES[$module->value]);
        $this->actingAs($owner)->get($url)->assertOk();

        foreach ($module->requiredBy() as $dependent) {
            app(Modules::class)->set($dependent, false, $owner);
        }
        app(Modules::class)->set($module, false, $owner);

        $this->actingAs($owner)->get($url)->assertNotFound();
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()
            ->assertInertia(fn ($page) => $page->where("modules.{$module->value}", false));

        app(Modules::class)->set($module, true, $owner);
        $this->actingAs($owner)->get($url)->assertOk();
    }

    public function test_actions_are_refused_too(): void
    {
        Settings::set(Modules::KEY, ['commitments' => false, 'agreements' => false]);

        $this->actingAs($this->owner())->post(route('finance.cards.store'), [])->assertNotFound();
        $this->get(route('sign.show', 'any-token'))->assertNotFound();
    }

    public function test_flags_for_the_calendars_follow_their_modules(): void
    {
        Settings::set(Modules::KEY, ['commitments' => false, 'payroll' => false, 'employment' => false]);

        $this->actingAs($this->owner())->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('auth.can.payments', false)->where('auth.can.calendar', false)
            ->where('timeOffCount', 0)->where('inboxCounts.payments', 0)
            ->where('modules.invoicing', true));
    }

    public function test_guests_still_reach_the_login_page_first(): void
    {
        Settings::set(Modules::KEY, ['equity' => false]);

        $this->get(route('equity.index'))->assertRedirect(route('login'));
        // Nor do they learn what the instance uses.
        $this->get(route('login'))->assertOk()->assertInertia(fn ($page) => $page->where('modules', []));
    }
}
