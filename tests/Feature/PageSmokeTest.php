<?php

namespace Tests\Feature;

use App\Enums\JournalType;
use App\Models\Agreement;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\EquityGrant;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\PostingRule;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->ruleWithDraft();
    }

    /** The demo data has no posting rule: add one, with a draft recorded by it. */
    private function ruleWithDraft(): void
    {
        $owner = User::query()->owners()->firstOrFail();
        $entity = Entity::query()->firstOrFail();
        $account = fn (string $code): string => (string) $entity->glAccounts()->where('code', $code)->value('id');
        $line = fn (string $side, string $code): array => ['side' => $side, 'account' => $account($code), 'amount' => 'amount', 'currency' => '', 'rate' => '', 'counterparty' => '', 'description' => ''];
        $this->actingAs($owner)->post(route('finance.rules.store'), ['entity_id' => $entity->id, 'name' => 'Smoke', 'definition' => [
            'description' => '',
            'fields' => [['key' => 'amount', 'label' => 'Amount', 'kind' => 'amount', 'required' => true, 'currency' => '', 'help' => '']],
            'lines' => [$line('debit', '6800'), $line('credit', '2100')],
        ]])->assertSessionHasNoErrors();
        $rule = PostingRule::query()->sole();
        $this->post(route('finance.rules.entries.store', $rule), ['version_id' => $rule->current()->id, 'date' => now()->toDateString(), 'values' => ['amount' => '10'], 'post' => false])
            ->assertSessionHasNoErrors();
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
            'entry' => JournalEntry::query()->where('status', 'draft')->whereNot('type', JournalType::Rule)->value('id'),
            'rule' => PostingRule::query()->value('id'),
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
            $own = $name === 'finance.rules.entries.edit' ? ['entry' => JournalEntry::query()->where('type', JournalType::Rule)->value('id')] : [];
            $pages[] = [$name, route($name, array_intersect_key([...$bindings, ...$own], array_flip($params)))];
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

    /** Core pages cope without any module; pages of modules are gone. */
    public function test_no_page_errors_with_every_module_off(): void
    {
        $pages = $this->pages();
        Settings::set(Modules::KEY, array_fill_keys(array_column(Module::cases(), 'value'), false));

        foreach (User::query()->where('email', 'like', '%@example.com')->get() as $user) {
            foreach ($pages as [$name, $url]) {
                $status = $this->actingAs($user)->get($url)->status();
                $this->assertLessThan(500, $status, "{$user->email}: {$name} ({$url}) returned {$status}");
            }
        }
    }

    /** @return array<string, array{Module}> */
    public static function modules(): array
    {
        return array_column(array_map(fn (Module $m) => [$m->value, [$m]], Module::cases()), 1, 0);
    }

    #[DataProvider('modules')]
    public function test_no_page_errors_with_one_module_off(Module $module): void
    {
        $pages = $this->pages();
        Settings::set(Modules::KEY, array_fill_keys(array_map(fn (Module $m) => $m->value, [$module, ...$module->requiredBy()]), false));

        foreach (User::query()->where('email', 'like', '%@example.com')->get() as $user) {
            foreach ($pages as [$name, $url]) {
                $status = $this->actingAs($user)->get($url)->status();
                $this->assertLessThan(500, $status, "{$user->email}: {$name} ({$url}) returned {$status}");
            }
        }
    }

    /** The books are the books: a module that is off hides screens, not figures. */
    public function test_reports_say_the_same_whatever_modules_are_off(): void
    {
        // A month with something in it, not wherever today happens to be.
        $this->travelTo(JournalEntry::query()->where('status', 'posted')->whereHas('lines.account', fn ($q) => $q->where('type', 'expense'))->max('date'));
        $owner = User::query()->owners()->firstOrFail();
        $reports = array_filter($this->pages(), fn (array $p) => Str::is(['finance.reports.*', 'pnl.index'], $p[0]));
        $this->assertGreaterThan(2, count($reports));
        $read = function () use (&$reports, $owner): array {
            $this->app->forgetScopedInstances();
            $said = [];
            foreach ($reports as [$name, $url]) {
                $props = $this->actingAs($owner->fresh())->get($url)->assertOk()->inertiaProps();
                $said[$name] = array_diff_key($props, array_flip(['auth', 'modules', 'inboxCount', 'inboxCounts', 'timeOffCount']));
            }

            return $said;
        };
        $before = $read();
        $this->assertNotEmpty(array_filter(array_column($before['pnl.index']['statement']['rows'], 'actual'), fn (?string $v) => (float) $v !== 0.0));
        // Budgets stay on: without them the P&L rightly has no budget columns.
        // Accounting first stays on too: the trial balance is its page.
        $off = fn (Module ...$on) => Settings::set(Modules::KEY, array_fill_keys(array_diff(array_column(Module::cases(), 'value'), array_column($on, 'value')), false));
        $off(Module::Budgets, Module::Accounting);
        $this->assertEquals($before, $read());

        $off(Module::Budgets);
        unset($before['finance.reports.trial-balance']);
        $reports = array_filter($reports, fn (array $p) => $p[0] !== 'finance.reports.trial-balance');
        $this->assertEquals($before, $read());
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
