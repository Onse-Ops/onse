<?php

namespace Tests\Feature\Household;

use App\Documents\DocumentTypes;
use App\Enums\MoneyAccountType;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Rules\RuleStarters;
use App\Ledger\Things;
use App\Models\BudgetVersion;
use App\Models\DocumentType;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Locales;
use App\Support\Settings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/** What an instance installed as a household starts with, and who may do what in it. */
class HouseholdEditionTest extends HouseholdTestCase
{
    private function account(Entity $books, string $code): GlAccount
    {
        return GlAccount::query()->where('entity_id', $books->id)->where('code', $code)->firstOrFail();
    }

    private function bank(Entity $books, string $name = 'Bank'): MoneyAccount
    {
        $gl = ChartOfAccounts::createChild(ChartOfAccounts::system($books, MoneyAccountType::Bank->parentSystemKey()), $name, ['currency_code' => 'EUR']);

        return MoneyAccount::query()->create(['entity_id' => $books->id, 'gl_account_id' => $gl->id, 'name' => $name, 'type' => MoneyAccountType::Bank, 'currency_code' => 'EUR']);
    }

    public function test_a_new_instance_is_a_household_from_the_start(): void
    {
        $this->assertSame(Edition::Household, Edition::current());
        $this->assertSame('household', Settings::get(Edition::KEY));

        $this->assertEqualsCanonicalizing(['owner', 'adult', 'viewer'], Role::query()->pluck('name')->all());
        $this->assertTrue($this->theOwner()->access()->isOwner);
        $this->assertSame(array_column(config('household.pnl.lines'), 'code'), DB::table('pnl_lines')->orderBy('position')->pluck('code')->all());
        $this->assertEqualsCanonicalizing(array_keys(config('household.document_types')), DocumentType::query()->pluck('key')->all());

        $on = array_keys(array_filter(Modules::flags()));
        $this->assertEqualsCanonicalizing(['budgets', 'commitments'], $on);

        // Every deploy runs the seeder again: nothing is added twice or put back.
        Role::findByName(SystemRole::Viewer)?->syncPermissions(['finance.view']);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(3, Role::query()->count());
        $this->assertSame(['finance.view'], Role::findByName(SystemRole::Viewer)?->permissions());
    }

    public function test_it_can_not_be_installed_before_it_is_finished(): void
    {
        $this->assertSame([Edition::Business], Edition::installable());
        $this->app['env'] = 'production';
        try {
            Edition::current();
            $this->fail('household was accepted');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Use one of: business.', $e->getMessage());
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_new_books_get_family_categories_each_counted_in_the_report(): void
    {
        $books = $this->books();
        $this->assertSame(array_column(config('household.chart'), 'name'), $books->glAccounts()->orderBy('id')->pluck('name')->all());

        // Nothing falls out of the report: each category has a line.
        $loose = GlAccount::query()->where('entity_id', $books->id)->whereIn('type', ['revenue', 'expense'])->where('is_postable', true)->whereNull('pnl_line_id')->pluck('name')->all();
        $this->assertSame([], $loose);

        // The result is what is left over, and what things are worth doesn't change it.
        $lines = collect(config('household.pnl.lines'));
        $this->assertSame('left_over', $lines->where('kind', 'subtotal')->sole()['code']);
        $this->assertSame('value_change', $lines->last()['code']);

        $this->assertSame(
            ['Deposits we get back', 'Property', 'Vehicles', 'Investments', 'Other things of value', 'Mortgage and loans', 'Credit cards', 'Other debts'],
            Things::kinds([$books->id])->orderBy('code')->pluck('name')->all(),
        );
    }

    public function test_category_names_are_in_the_language_of_the_books_whoever_adds_them(): void
    {
        Settings::set(Edition::BOOKS_LOCALE, 'uk');
        $this->app->setLocale('pt');
        $books = $this->books();
        $this->assertSame('Продукти', $this->account($books, '5110')->name);
        $this->assertSame('Exchange differences', config('household.chart')[array_search('7100', array_column(config('household.chart'), 'code'), true)]['name']);
        $this->assertSame('Курсові різниці', ChartOfAccounts::system($books, 'fx_gain_loss')->name);

        // Not a language we have: English rather than nothing.
        Settings::set(Edition::BOOKS_LOCALE, '../xx');
        $this->assertSame('Groceries', $this->account($this->books('TWO'), '5110')->name);
    }

    public function test_every_name_it_starts_with_is_translated(): void
    {
        $names = [...array_column(config('household.chart'), 'name'), ...array_column(config('household.pnl.lines'), 'name')];
        foreach (array_diff(Locales::supported(), ['en']) as $locale) {
            $known = json_decode(File::get(lang_path("{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([], array_values(array_diff($names, array_keys($known))), $locale);
        }
        // Two categories that read the same can't be told apart in a list.
        foreach (Locales::supported() as $locale) {
            $categories = array_map(fn (array $a) => __($a['name'], [], $locale), array_filter(config('household.chart'), fn (array $a) => $a['postable'] ?? true));
            $this->assertSame([], array_values(array_diff_assoc($categories, array_unique($categories))), $locale);
        }
    }

    public function test_document_types_are_a_familys_own(): void
    {
        $offered = array_column(DocumentTypes::options(DocumentTypes::COMPANIES), 'label');
        $this->assertContains('Warranty or receipt', $offered);
        $this->assertSame('Other document', end($offered));
        $this->assertNotContains('NDA', $offered);
        // Enough to write one with a nanny when agreements are turned on.
        $this->assertEqualsCanonicalizing(['contract', 'other'], DocumentTypes::keys(DocumentTypes::PEOPLE));
        $this->assertContains('home.lease', DocumentTypes::keys(DocumentTypes::COUNTERPARTIES));
        foreach (array_keys(config('household.document_types')) as $key) {
            $this->assertNotNull(DocumentTypes::defaultLabel($key), $key);
            if ($key !== DocumentTypes::OTHER) {
                $this->assertNotSame('Other document', DocumentTypes::defaultLabel($key), $key);
            }
        }
    }

    public function test_an_adult_runs_the_money_and_nothing_else(): void
    {
        $books = $this->books();
        $bank = $this->bank($books);
        $adult = $this->family(SystemRole::Adult, $books);
        $this->actingAs($adult);

        $this->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $books->id, 'date' => now()->toDateString(), 'money_account_id' => $bank->id, 'category_id' => $this->account($books, '5110')->id,
            'amount' => '42.10', 'description' => 'Market', 'post' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue(JournalEntry::query()->sole()->isPosted());
        $this->post(route('finance.reports.net-worth.store'), ['entity_id' => $books->id, 'kind_id' => $this->account($books, '1700')->id, 'name' => 'Flat', 'date' => now()->toDateString(), 'amount' => '300000'])->assertSessionHasNoErrors();
        $this->get(route('finance.categories.index', ['entity' => $books->id]))->assertOk()->assertInertia(fn ($p) => $p->where('canManage', true));

        foreach (['admin.users.index', 'admin.roles.index', 'modules.index', 'document-types.index'] as $name) {
            $this->assertTrue(app('router')->has($name), $name);
            $this->get(route($name))->assertForbidden();
        }
        // Accountant's tools are off for everyone.
        $this->get(route('finance.reports.trial-balance'))->assertNotFound();
        $this->actingAs($this->theOwner())->get(route('finance.reports.trial-balance'))->assertNotFound();
    }

    public function test_a_viewer_sees_the_money_and_changes_nothing(): void
    {
        $books = $this->books();
        $bank = $this->bank($books);
        $viewer = $this->family(SystemRole::Viewer, $books);
        $this->actingAs($viewer)->get(route('finance.reports.net-worth', ['entity' => $books->id]))->assertOk()->assertInertia(fn ($p) => $p->where('form', null));
        $this->get(route('finance.transactions.index'))->assertOk();

        $this->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $books->id, 'date' => now()->toDateString(), 'money_account_id' => $bank->id, 'category_id' => $this->account($books, '5110')->id, 'amount' => '1', 'description' => 'x',
        ])->assertForbidden();
        $this->post(route('finance.categories.store'), ['entity_id' => $books->id])->assertForbidden();
        $this->assertSame(0, JournalEntry::query()->count());

        // No right in the role changes anything.
        $changes = array_filter(SystemRole::Viewer->defaultPermissions(), fn (Permission $p) => ! str_ends_with($p->value, '.view') && $p !== Permission::ReportsConsolidated);
        $this->assertSame([], $changes);
    }

    public function test_private_books_stay_private_except_to_the_owner(): void
    {
        $ours = $this->books();
        $mine = $this->books('MINE');
        $adult = $this->family(SystemRole::Adult, $ours);
        $other = $this->family(SystemRole::Adult, $ours);
        $other->assignRole(SystemRole::Adult, $mine);

        $sees = fn (User $u, Entity $e) => $this->actingAs($u->fresh())->get(route('finance.reports.net-worth', ['entity' => $e->id]))->status();
        $this->assertSame([200, 403], [$sees($adult, $ours), $sees($adult, $mine)]);
        $this->assertSame([200, 200], [$sees($other, $ours), $sees($other, $mine)]);
        $this->assertSame(200, $sees($this->theOwner(), $mine));
    }

    public function test_accounting_can_be_turned_on_and_its_ready_made_rules_find_their_accounts(): void
    {
        $books = $this->books();
        Settings::set(Modules::KEY, [Module::Accounting->value => true]);
        $this->app->forgetScopedInstances();
        $this->actingAs($this->theOwner())->get(route('finance.reports.trial-balance'))->assertOk();

        preg_match_all("/'code:(\d+)'/", File::get((new \ReflectionClass(RuleStarters::class))->getFileName()), $codes);
        $this->assertNotEmpty($codes[1]);
        foreach (array_unique($codes[1]) as $code) {
            $this->assertTrue($this->account($books, $code)->is_postable, $code);
        }
    }

    private function spend(Entity $books, MoneyAccount $bank, string $amount, string $code = '5110', string $type = 'expense'): JournalEntry
    {
        $this->post(route('finance.transactions.store', $type), ['entity_id' => $books->id, 'date' => now()->toDateString(), 'money_account_id' => $bank->id,
            'category_id' => $this->account($books, $code)->id, 'amount' => $amount, 'description' => 'x', 'post' => true])->assertSessionHasNoErrors();

        return JournalEntry::query()->latest('id')->firstOrFail();
    }

    public function test_an_adult_approves_what_the_owner_recorded_above_the_limit(): void
    {
        $books = $this->books();
        $books->update(['expense_approval_threshold' => '500']);
        $bank = $this->bank($books);
        $adult = $this->family(SystemRole::Adult, $books);

        $this->actingAs($this->theOwner());
        $entry = $this->spend($books, $bank, '900');
        $this->assertFalse($entry->isPosted());
        $this->actingAs($this->family(SystemRole::Viewer, $books))->post(route('finance.transactions.post', $entry))->assertForbidden();
        $this->actingAs($adult)->post(route('finance.transactions.post', $entry))->assertSessionHasNoErrors();
        $this->assertTrue($entry->refresh()->isPosted());

        // Never their own.
        $own = $this->spend($books, $bank, '900');
        $this->post(route('finance.transactions.post', $own));
        $this->assertFalse($own->refresh()->isPosted());
    }

    public function test_a_change_in_value_is_not_income_or_spending_on_the_dashboard(): void
    {
        $this->travelTo('2026-06-15 09:00');
        $books = $this->books();
        $bank = $this->bank($books);
        $this->actingAs($this->theOwner());
        $this->spend($books, $bank, '3000', '4010', 'income');
        $this->spend($books, $bank, '1000');
        $value = fn (array $thing, string $date, string $amount) => $this->post(route('finance.reports.net-worth.store'), ['entity_id' => $books->id, 'date' => $date, 'amount' => $amount, ...$thing])->assertSessionHasNoErrors();
        $value(['kind_id' => $this->account($books, '1700')->id, 'name' => 'Flat'], '2026-06-02', '300000');
        $value(['account_id' => GlAccount::query()->where('name', 'Flat')->value('id')], '2026-06-10', '310000');

        $month = $this->get(route('dashboard'))->assertOk()->inertiaProps('widgets')['month'];
        $this->assertSame(['3000', '1000', '2000'], [$month['in'], $month['out'], $month['left']]);
    }

    public function test_filling_a_budget_from_pay_says_when_the_report_has_no_line_for_it(): void
    {
        $this->travelTo('2026-06-15 09:00');
        Settings::set(Modules::KEY, [Module::Employment->value => true]);
        $this->app->forgetScopedInstances();
        $books = $this->books();
        $this->actingAs($this->theOwner())->post(route('budgets.store'), ['year' => 2026, 'name' => 'Plan'])->assertSessionHasNoErrors();
        $version = BudgetVersion::query()->sole();
        $fill = fn () => $this->post(route('budgets.apply', $version), ['entity_id' => $books->id, 'action' => 'from_compensation']);

        $fill()->assertSessionHasNoErrors(); // nobody is paid: nothing to miss
        $nanny = Engagement::query()->create(['person_id' => Person::factory()->create()->id, 'entity_id' => $books->id, 'type' => 'employment', 'title' => 'Nanny', 'start_date' => '2026-01-01']);
        $nanny->compensations()->create(['amount' => '800', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $fill()->assertSessionHasErrors();
        $this->assertSame(0, $version->amounts()->count());
    }
}
