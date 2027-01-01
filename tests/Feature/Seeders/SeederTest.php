<?php

namespace Tests\Feature\Seeders;

use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\Edition;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_seeder_is_idempotent_and_keeps_customisations(): void
    {
        $finance = Role::findByName(SystemRole::Finance);
        $finance->syncPermissions(['finance.view']);

        $this->seed(RoleSeeder::class);
        $this->seed(RoleSeeder::class);

        $this->assertSame(count(Edition::Business->systemRoles()), Role::query()->count());
        $this->assertSame(['finance.view'], $finance->fresh()->permissions());
    }

    public function test_admin_seeder_creates_a_global_owner(): void
    {
        config(['onse.admin.email' => 'Boss@Example.com', 'onse.admin.name' => 'Boss', 'onse.admin.password' => 'secret-pass']);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $boss = User::query()->where('email', 'boss@example.com')->firstOrFail();
        $this->assertTrue($boss->access()->isOwner);
        $this->assertSame(1, $boss->roleAssignments()->count());
        $this->assertTrue(password_verify('secret-pass', $boss->password));
    }

    public function test_the_owner_starts_in_the_language_of_the_instance(): void
    {
        config(['onse.admin.email' => 'ru@example.com', 'app.locale' => 'ru']);
        $this->seed(DatabaseSeeder::class);
        $owner = User::query()->where('email', 'ru@example.com')->sole();
        $this->assertSame('ru', $owner->locale);

        // Their own choice stays, and an unknown language doesn't stop a start.
        $owner->update(['locale' => 'pt']);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('pt', $owner->fresh()->locale);
        $owner->roleAssignments()->delete();
        config(['onse.admin.email' => 'xx@example.com', 'app.locale' => 'xx']);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('en', User::query()->where('email', 'xx@example.com')->value('locale'));
    }

    public function test_the_next_start_does_not_bring_back_the_email_an_owner_left(): void
    {
        config(['onse.admin.email' => 'first@example.com', 'onse.admin.password' => 'from-the-env-file']);
        $this->seed(DatabaseSeeder::class);
        $owner = User::query()->where('email', 'first@example.com')->sole();
        $owner->forceFill(['email' => 'moved@example.com', 'password' => 'my-own-password'])->save();

        $this->seed(DatabaseSeeder::class);
        $this->assertSame(['moved@example.com'], User::query()->owners()->pluck('email')->all());
        $this->assertDatabaseMissing('users', ['email' => 'first@example.com']);
        $this->assertTrue(password_verify('my-own-password', $owner->fresh()->password));
    }

    public function test_demo_data_only_when_enabled(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('entities', 0);

        config(['onse.seed_demo_data' => true]);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseHas('entities', ['code' => 'HOLD']);
        $this->assertDatabaseHas('users', ['email' => 'manager@example.com']);
    }
}
