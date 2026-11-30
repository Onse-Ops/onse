<?php

namespace Tests\Feature;

use App\Models\Agreement;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\EquityGrant;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Every GET page renders (no server error) with the demo data, for the
 * owner and for each demo role (who may get 403s, never 500s).
 */
class PageSmokeTest extends TestCase
{
    use RefreshDatabase;

    private const SKIP = ['sign.', 'logout', 'password.', 'two-factor', 'passkey', 'auth.authentik', 'well-known', 'login', 'storage.', 'sanctum.', 'verification.', 'home', 'mcp', 'confirm'];

    /** Downloads and JSON endpoints are covered by their own tests. */
    private const FILES = ['export', 'download', 'payslip', 'invoice', 'logo', 'candidates', 'lookup', 'preview'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['onse.seed_demo_data' => true, 'onse.admin.email' => 'owner@example.com']);
        $this->seed(DatabaseSeeder::class);
    }

    /** @return array<string, int> */
    private function bindings(): array
    {
        return array_filter([
            'entity' => Entity::query()->value('id'),
            'person' => Person::query()->value('id'),
            'run' => PayrollRun::query()->value('id'),
            'version' => BudgetVersion::query()->value('id'),
            'grant' => EquityGrant::query()->value('id'),
            'agreement' => Agreement::query()->value('id'),
            'entry' => JournalEntry::query()->where('status', 'draft')->value('id'),
            'moneyAccount' => MoneyAccount::query()->value('id'),
            'money_account' => MoneyAccount::query()->value('id'),
        ]);
    }

    /** @return list<array{string, string}> name, url */
    private function pages(): array
    {
        $bindings = $this->bindings();
        $pages = [];
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            $name = (string) $route->getName();
            if (! in_array('GET', $route->methods(), true) || $name === '' || Str::startsWith($name, self::SKIP)) {
                continue;
            }
            if (Str::contains($name, self::FILES) || Str::startsWith($route->uri(), ['mcp', 'api/', 'up', '_'])) {
                continue;
            }
            $params = $route->parameterNames();
            if (array_diff($params, array_keys($bindings)) !== []) {
                continue; // nothing to bind in demo data
            }
            $pages[] = [$name, route($name, array_intersect_key($bindings, array_flip($params)))];
        }

        return $pages;
    }

    public function test_every_page_renders_for_the_owner(): void
    {
        $owner = User::query()->owners()->firstOrFail();
        $pages = $this->pages();
        $this->assertGreaterThan(40, count($pages));

        foreach ($pages as [$name, $url]) {
            $status = $this->actingAs($owner)->get($url)->status();
            $this->assertLessThan(400, $status, "{$name} ({$url}) returned {$status}");
        }
    }

    public function test_no_page_errors_for_any_demo_role(): void
    {
        $pages = $this->pages();
        foreach (User::query()->where('email', 'like', '%@example.com')->get() as $user) {
            foreach ($pages as [$name, $url]) {
                $status = $this->actingAs($user)->get($url)->status();
                $this->assertLessThan(500, $status, "{$user->email}: {$name} ({$url}) returned {$status}");
            }
        }
    }
}
