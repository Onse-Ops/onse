<?php

namespace Tests\Mobile;

use App\Banking\BankInbox;
use App\Models\BudgetVersion;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\EquityGrant;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\Role;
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

    /** Files, answers to other services, and pages the tests save by themselves. */
    private const SKIP = ['sign.', 'logout', 'auth.authentik', 'well-known', 'storage.', 'sanctum.', 'verification.', 'mcp', 'login', 'password.', 'two-factor', 'passkey', 'confirm', 'setup.'];

    private const FILES = ['export', 'download', 'payslip', 'logo', 'candidates', 'lookup', 'preview', 'documents.show', 'attachments.show', '.pdf', 'lines.invoice'];

    /** Where check-mobile.mjs puts the build, as seen from public/. */
    private const BUILD = '../storage/framework/testing/phone/build';

    /**
     * @param  array<string, int>  $records  route parameter => id
     * @param  array<string, array<string, int>>  $own  route name => the same, for that page only
     */
    private function savePages(string $edition, array $records = [], array $own = []): void
    {
        $pages = $this->pagesToSave($records, $own);
        $this->assertGreaterThan(40, count($pages));
        $this->save($edition, $pages, User::query()->owners()->firstOrFail());
    }

    /**
     * @param  array<string, string>  $pages  name => url
     * @param  User|null  $user  null = someone not signed in
     */
    private function save(string $edition, array $pages, ?User $user, string $part = 'all'): void
    {
        $dir = storage_path('framework/testing/phone');
        Vite::useHotFile($dir.'/no-dev-server');
        Vite::useBuildDirectory(self::BUILD);

        // Russian has the longest words of our languages.
        $user?->forceFill(['locale' => 'ru'])->save();
        $this->app['auth']->forgetGuards();

        $saved = [];
        $gone = [];
        foreach ($pages as $name => $url) {
            $this->app->forgetScopedInstances();
            if ($user !== null) {
                $this->actingAs($user->fresh());
            }
            $response = $this->get($url, ['Accept-Language' => 'ru']);
            if ($response->status() === 200 && str_contains((string) $response->headers->get('Content-Type'), 'html')) {
                $saved["{$edition}.{$name}"] = str_replace([url('/').'/', self::BUILD], ['/', 'build'], (string) $response->getContent());
            } elseif ($response->status() >= 400 && $this->moduleIsOn($name)) {
                $gone[] = "{$name}: {$response->status()}";
            }
        }

        // A page that only opens for some other record would go unchecked.
        $this->assertSame([], $gone, 'These pages need a record of their own.');
        file_put_contents("{$dir}/{$edition}.{$part}.json", json_encode($saved, JSON_THROW_ON_ERROR));
    }

    /** Lines waiting in the bank inbox, as long as banks write them. */
    private function bankLines(MoneyAccount $account): void
    {
        $line = fn (string $amount, string $text, string $who): array => ['date' => now()->subDays(2)->toDateString(), 'amount' => $amount, 'description' => $text, 'reference' => md5($text), 'counterparty' => $who];
        app(BankInbox::class)->importLines($account, [
            $line('-1284.35', 'CARD PAYMENT 4417******1183 SUPERMERCADO CONTINENTE MODELO LISBOA PT 27DEC', 'Modelo Continente Hipermercados S.A.'),
            $line('12500.00', 'SEPA CREDIT TRANSFER REF NL-2026-000118 CONSULTING YEARLY REPORT', 'Northern Lights Consulting and Partners'),
        ], 'statement.csv', [], User::query()->owners()->firstOrFail());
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
    private function pagesToSave(array $records, array $own): array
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
            'user' => User::query()->owners()->value('id'),
            'role' => Role::query()->value('id'),
        ]);

        $pages = [];
        $unbound = [];
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            $name = (string) $route->getName();
            if (! in_array('GET', $route->methods(), true) || $name === '' || in_array($name, [...self::BY_HAND, ...$this->notHere()], true)
                || Str::startsWith($name, self::SKIP) || Str::contains($name, self::FILES)
                || Str::startsWith($route->uri(), ['mcp', 'api/', 'up', '_'])) {
                continue;
            }
            if ($name === 'finance.transactions.create') {
                foreach (['expense', 'income', 'transfer', 'intercompany', 'manual'] as $type) {
                    $pages["{$name}.{$type}"] = route($name, $type);
                }
                $pages = array_diff_key($pages, array_flip($this->notHere()));

                continue;
            }
            $records = [...$bindings, ...($own[$name] ?? [])];
            if (array_diff($route->parameterNames(), array_keys($records)) !== []) {
                $unbound[] = $name;

                continue;
            }
            $pages[$name] = route($name, array_intersect_key($records, array_flip($route->parameterNames())));
        }
        $unbound = array_filter($unbound, $this->moduleIsOn(...));
        $this->assertSame([], array_values($unbound), 'Add a record for these pages, or name them in BY_HAND or FILES.');

        return $pages;
    }
}
