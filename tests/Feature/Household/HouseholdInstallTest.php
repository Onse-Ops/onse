<?php

namespace Tests\Feature\Household;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\User;
use App\Modules\Edition;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\HouseholdDemoSeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/** What a family gets when they install it, and the sample data to try it with. */
class HouseholdInstallTest extends HouseholdTestCase
{
    /** @return list<array{string}> */
    public static function days(): array
    {
        // The first and last of a month, a leap day and the turn of a year.
        return [['2027-01-01'], ['2027-03-31'], ['2028-02-29'], ['2026-12-31'], ['2027-06-15']];
    }

    #[DataProvider('days')]
    public function test_the_sample_family_fills_the_home_screen_on_any_day(string $day): void
    {
        $this->travelTo($day.' 10:00');
        config(['onse.seed_demo_data' => true]);
        $this->seed(DatabaseSeeder::class);

        $page = $this->actingAs($this->theOwner())->get(route('dashboard'))->assertOk()->assertInertia(fn ($p) => $p->component('home')->where('setup', false));
        $widgets = $page->inertiaProps('widgets');
        $this->assertSame(3, $widgets['month']['usual']['months']);
        $this->assertGreaterThan(0, (float) $widgets['month']['usual']['left']);
        $this->assertNotEmpty($widgets['budget']['lines']);
        $this->assertCount(3, $widgets['due']['coming']);
        $this->assertSame([], $widgets['due']['short']);
        foreach ($widgets['have']['accounts'] as $account) {
            $this->assertTrue($account['name'] === 'Visa' || (float) $account['native'] >= 0, "{$account['name']} is below zero");
        }
        $this->assertSame(0, JournalEntry::query()->whereDate('date', '>', $day)->count());
        $this->artisan('ledger:verify')->assertSuccessful();

        // A second start adds nothing.
        $entries = JournalEntry::query()->count();
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($entries, JournalEntry::query()->count());
    }

    public function test_the_sample_accounts_see_what_their_roles_allow(): void
    {
        $this->seed(HouseholdDemoSeeder::class);
        $home = Entity::query()->where('name', 'Our home')->sole();
        $own = Entity::query()->where('code', 'BO')->sole();
        $adult = User::query()->where('email', 'adult@example.com')->sole();
        $viewer = User::query()->where('email', 'viewer@example.com')->sole();

        $this->assertTrue($adult->can('finance.post', $home) && $adult->can('finance.post', $own));
        $this->assertTrue($viewer->can('finance.view', $home));
        $this->assertFalse($viewer->can('finance.post', $home) || $viewer->can('finance.view', $own));

        config(['onse.demo' => true]);
        $this->assertSame(['owner@example.com', 'adult@example.com', 'viewer@example.com'], array_column($this->get(route('login'))->inertiaProps('demoAccounts'), 'email'));
    }

    public function test_sample_data_stays_away_from_books_in_use(): void
    {
        $this->books();
        $this->seed(HouseholdDemoSeeder::class);
        $this->assertSame(1, Entity::query()->count());
        $this->assertDatabaseMissing('users', ['email' => 'adult@example.com']);
    }

    public function test_a_first_sign_in_through_sso_opens_no_books(): void
    {
        $this->assertNull(Edition::Household->ssoDefaultRole());
        $this->assertSame(SystemRole::Employee->value, Edition::Business->ssoDefaultRole());
    }

    public function test_the_compose_file_installs_a_household_and_backs_it_up(): void
    {
        $services = Yaml::parseFile(base_path('docker-compose.household.yml'))['services'];
        $app = $services['app']['environment'];
        $this->assertSame(['household', 'all', 'production'], [$app['ONSE_EDITION'], $app['CONTAINER_MODE'], $app['APP_ENV']]);
        $this->assertArrayNotHasKey('SEED_DEMO_DATA', $app);
        $this->assertArrayNotHasKey('DEMO_MODE', $app);
        // Backups read the same files and database version as the app's.
        $this->assertContains('storage:/storage', $services['backup']['volumes']);
        $this->assertContains('storage:/app/storage', $services['app']['volumes']);
        $this->assertSame($services['postgres']['image'], $services['backup']['image']);
    }

    public function test_the_tab_shows_the_name_of_the_instance(): void
    {
        config(['onse.name' => 'Onse Home']);
        $this->get(route('login'))->assertSee('<meta name="application-name" content="Onse Home">', false);
        config(['onse.name' => null]);
        $this->get(route('login'))->assertDontSee('application-name', false);
    }
}
