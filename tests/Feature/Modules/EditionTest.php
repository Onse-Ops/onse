<?php

namespace Tests\Feature\Modules;

use App\Enums\AccountType;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Modules\Edition;
use App\Modules\Module;
use App\Support\Settings;
use App\Support\Translations;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class EditionTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{Edition}> */
    public static function editions(): array
    {
        return array_column(array_map(fn (Edition $e) => [$e->value, [$e]], Edition::cases()), 1, 0);
    }

    /** @return list<string> keys of the system accounts the engine looks up, read from its code */
    private static function neededKeys(): array
    {
        $keys = array_map(fn (MoneyAccountType $t) => $t->parentSystemKey(), MoneyAccountType::cases());
        foreach (File::allFiles(app_path()) as $file) {
            // The key argument: one literal, or a choice of two.
            preg_match_all('/(?:ChartOfAccounts|self)::system\(\$\w+, ([^)]*)|[\'"]?system_key[\'"]?(?:, | === )(\'\w+\')/', $file->getContents(), $calls, PREG_SET_ORDER);
            foreach ($calls as $call) {
                preg_match_all("/'([a-z_]+)'/", (string) end($call), $literals);
                $keys = [...$keys, ...$literals[1]];
            }
        }

        return array_values(array_unique($keys));
    }

    public function test_the_keys_the_engine_needs_are_found_in_its_code(): void
    {
        $needed = self::neededKeys();
        foreach (['fx_gain_loss', 'opening_balance', 'network_fees', 'retained_earnings', 'vat_payable', 'vat_recoverable', 'accounts_receivable', 'accounts_payable', 'salaries_payable',
            'owed_by_individuals', 'owed_to_individuals', 'crypto_assets', 'cash_and_equivalents', 'ic_receivables', 'ic_payables', 'contractor_expense', 'salaries_expense', 'taxes_payable', 'employer_tax_expense', 'other_income'] as $key) {
            $this->assertContains($key, $needed);
        }
    }

    #[DataProvider('editions')]
    public function test_its_chart_has_every_account_the_engine_looks_up(Edition $edition): void
    {
        $chart = collect($edition->chartTemplate());
        $keys = $chart->pluck('key')->filter();
        $this->assertSame([], array_values(array_diff(self::neededKeys(), $keys->all())));
        $this->assertSame($keys->count(), $keys->unique()->count(), 'one account per key');

        // Invoices between our own books need one of each (Invoices::intercompanyAccount).
        $this->assertEqualsCanonicalizing(['revenue', 'expense'], $chart->where('ic', true)->pluck('type')->all());

        // A parent comes before its children, or they would be created without it.
        $seen = [];
        foreach ($chart as $row) {
            $this->assertNotContains($row['code'], $seen);
            $this->assertNotNull(AccountType::tryFrom($row['type']), $row['code']);
            if (isset($row['parent'])) {
                $this->assertContains($row['parent'], $seen, "{$row['code']} comes before its parent");
            }
            $seen[] = $row['code'];
        }
    }

    #[DataProvider('editions')]
    public function test_its_pnl_maps_accounts_of_its_chart_to_its_lines(Edition $edition): void
    {
        $chart = collect($edition->chartTemplate())->keyBy('code');
        $pnl = $edition->pnlTemplate();
        $lines = collect($pnl['lines'])->keyBy('code');
        $this->assertCount(count($pnl['lines']), $lines);
        foreach ($pnl['accounts'] as $code => $line) {
            $this->assertContains($chart->get((string) $code)['type'] ?? null, ['revenue', 'expense'], "account {$code}");
            $this->assertSame('line', $lines->get($line)['kind'] ?? null, "line {$line}");
        }
    }

    #[DataProvider('editions')]
    public function test_someone_can_own_it_and_its_modules_have_what_they_need(Edition $edition): void
    {
        $this->assertContains(SystemRole::Owner, $edition->systemRoles());
        foreach ($edition->defaultModules() as $module) {
            $this->assertSame([], array_udiff($module->requires(), $edition->defaultModules(), fn (Module $a, Module $b) => $a->value <=> $b->value));
        }
    }

    public function test_business_is_what_every_instance_had_so_far(): void
    {
        $this->assertSame(Edition::Business, Edition::current());
        $this->assertSame(Module::cases(), Edition::Business->defaultModules());
        $this->assertSame(config('chart_of_accounts'), Edition::Business->chartTemplate());
        $this->assertSame(array_column(config('pnl.lines'), 'code'), DB::table('pnl_lines')->orderBy('position')->pluck('code')->all());

        $entity = Entity::factory()->create();
        $this->assertSame(array_column(config('chart_of_accounts'), 'code'), $entity->glAccounts()->orderBy('id')->pluck('code')->all());
        $this->assertSame('software', DB::table('pnl_lines')->where('id', $entity->glAccounts()->where('code', '6400')->value('pnl_line_id'))->value('code'));
    }

    public function test_a_config_cached_before_editions_existed_means_business(): void
    {
        $onse = config('onse');
        unset($onse['edition']);
        config(['onse' => $onse]);

        $this->assertSame(Edition::Business, Edition::current());
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('business', Settings::get(Edition::KEY));
    }

    public function test_an_unknown_edition_is_refused_by_name(): void
    {
        config(['onse.edition' => 'houshold']);

        $this->expectExceptionMessage('ONSE_EDITION is "houshold", which is not an edition. Use one of: business, household.');
        Edition::current();
    }

    public function test_a_start_with_another_edition_stops_before_anything_is_written(): void
    {
        $this->assertSame('business', Settings::get(Edition::KEY), 'recorded at install');
        $this->seed(DatabaseSeeder::class);

        // As if the database came from an edition this one isn't.
        Settings::set(Edition::KEY, 'household');
        config(['onse.admin.email' => 'late@example.com']);
        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('the seeder ran');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('installed as "household", but ONSE_EDITION is "business"', $e->getMessage());
        }
        $this->assertDatabaseMissing('users', ['email' => 'late@example.com']);
        $this->assertSame('household', Settings::get(Edition::KEY));
    }

    public function test_an_instance_from_before_editions_is_recorded_as_a_business(): void
    {
        $migration = require database_path('migrations/2027_01_08_100000_record_the_edition.php');
        $recorded = fn () => Settings::get(Edition::KEY);

        // Roles exist, so it was installed before: a business whatever the variable says now.
        $migration->down();
        $this->assertNull($recorded());
        config(['onse.edition' => 'something-new']);
        $migration->up();
        $this->assertSame('business', $recorded());

        // A new database takes the variable, and refuses one it doesn't know.
        $migration->down();
        DB::table('roles')->delete();
        try {
            $migration->up();
            $this->fail('an unknown edition was recorded');
        } catch (RuntimeException) {
            $this->assertNull($recorded());
        }
        config(['onse.edition' => 'business']);
        $migration->up();
        $this->assertSame('business', $recorded());
    }

    public function test_a_business_keeps_the_words_and_document_types_of_the_app(): void
    {
        $this->assertNull(Edition::Business->wording());
        $this->assertSame('Counterparty', __('Counterparty', [], 'en'));
        $this->assertSame([], Translations::forLocale('en'));
        $this->assertSame(json_decode(File::get(lang_path('uk.json')), true), Translations::forLocale('uk'));

        $this->assertNull(Edition::Business->documentTypes());
        $this->assertTrue(DB::table('document_types')->where('key', 'nda')->exists());
        $this->assertFalse(DB::table('document_types')->where('key', 'like', 'home.%')->exists());
    }
}
