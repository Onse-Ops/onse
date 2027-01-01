<?php

namespace Tests\Mobile;

use App\Models\BudgetVersion;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\EquityGrant;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;

/**
 * Saves every page the owner can open, with sample data, for
 * scripts/check-mobile.mjs to lay out at phone size. Run by that script only:
 * tests/Mobile is in no PHPUnit suite.
 */
trait SavesPages
{
    /** Draws an uploaded PDF, which the saved pages don't have: look at it by hand. */
    private const BY_HAND = ['people.agreements.placements'];

    /** Pages without our layout, and files. */
    private const SKIP = ['sign.', 'logout', 'auth.authentik', 'well-known', 'storage.', 'sanctum.', 'verification.', 'mcp', 'login', 'password.', 'two-factor', 'passkey', 'confirm'];

    private const FILES = ['export', 'download', 'payslip', 'logo', 'candidates', 'lookup', 'preview'];

    /** Where check-mobile.mjs puts the build, as seen from public/. */
    private const BUILD = '../storage/framework/testing/phone/build';

    /**
     * @param  array<string, int>  $records  route parameter => id
     * @param  array<string, array<string, int>>  $own  route name => the same, for that page only
     */
    private function savePages(string $edition, array $records = [], array $own = []): void
    {
        $dir = storage_path('framework/testing/phone');
        Vite::useHotFile($dir.'/no-dev-server');
        Vite::useBuildDirectory(self::BUILD);

        // Russian has the longest words of our languages.
        $owner = User::query()->owners()->firstOrFail();
        $owner->forceFill(['locale' => 'ru'])->save();

        $saved = [];
        $gone = [];
        foreach ($this->pagesToSave($owner, $records, $own) as $name => $url) {
            $this->app->forgetScopedInstances();
            $response = $this->actingAs($owner->fresh())->get($url);
            if ($response->status() === 200 && str_contains((string) $response->headers->get('Content-Type'), 'html')) {
                $saved["{$edition}.{$name}"] = str_replace([url('/').'/', self::BUILD], ['/', 'build'], (string) $response->getContent());
            } elseif ($response->status() >= 400 && $this->moduleIsOn($name)) {
                $gone[] = $name;
            }
        }

        // A page that only opens for some other record would go unchecked.
        $this->assertSame([], $gone, 'These pages need a record of their own.');
        $this->assertGreaterThan(40, count($saved));
        file_put_contents("{$dir}/{$edition}.json", json_encode($saved, JSON_THROW_ON_ERROR));
    }

    /** @return list<string> pages this edition has no way to */
    protected function notHere(): array
    {
        return [];
    }

    private function moduleIsOn(string $name): bool
    {
        foreach (Router::getRoutes()->getByName($name)?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'module:') && ! Modules::on(Module::from(substr($middleware, 7)))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, int>  $records
     * @param  array<string, array<string, int>>  $own
     * @return array<string, string> route name => url
     */
    private function pagesToSave(User $owner, array $records, array $own): array
    {
        $draft = JournalEntry::query()->where('status', 'draft')->where('type', 'expense')->value('id');
        $own += $draft === null ? [] : ['finance.transactions.edit' => ['entry' => $draft]];
        $bindings = array_filter([
            ...$records,
            'entity' => Entity::query()->value('id'),
            'person' => Person::query()->value('id'),
            'run' => PayrollRun::query()->value('id'),
            'version' => BudgetVersion::query()->value('id'),
            'grant' => EquityGrant::query()->value('id'),
            'entry' => JournalEntry::query()->where('status', 'posted')->value('id'),
            'moneyAccount' => MoneyAccount::query()->value('id'),
            'money_account' => MoneyAccount::query()->value('id'),
            'counterparty' => Counterparty::query()->value('id'),
            'commitment' => Commitment::query()->value('id'),
            'user' => $owner->id,
            'type' => 'expense',
        ]);

        $pages = [];
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            $name = (string) $route->getName();
            if (in_array('GET', $route->methods(), true) && $name !== '' && ! in_array($name, [...self::BY_HAND, ...$this->notHere()], true)
                && ! Str::startsWith($name, self::SKIP) && ! Str::contains($name, self::FILES)
                && ! Str::startsWith($route->uri(), ['mcp', 'api/', 'up', '_'])
                && array_diff($route->parameterNames(), array_keys($bindings)) === []) {
                $pages[$name] = route($name, array_intersect_key([...$bindings, ...($own[$name] ?? [])], array_flip($route->parameterNames())));
            }
        }

        return $pages;
    }
}
