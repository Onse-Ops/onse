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
