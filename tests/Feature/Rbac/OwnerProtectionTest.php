<?php

namespace Tests\Feature\Rbac;

use App\Actions\Rbac\SyncSsoRoles;
use App\Enums\RoleSource;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\SsoGroupMapping;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression tests from the Phase 0 code review: owner escalation and
 * "no owner left" scenarios.
 */
class OwnerProtectionTest extends TestCase
{
    use RefreshDatabase;

    private function userAdmin(): User
    {
        $role = Role::create(['name' => 'user-admin', 'label' => 'User admin']);
        $role->syncPermissions(['users.manage']);

        return User::factory()->withRole($role)->create();
    }

    private function ownerRoleId(): int
    {
        return Role::findByName(SystemRole::Owner)->id;
    }

    public function test_non_owner_admin_cannot_make_themselves_owner(): void
    {
        $this->owner();
        $admin = $this->userAdmin();

        $this->actingAs($admin)->put(route('admin.users.update', $admin), [
            'name' => $admin->name, 'email' => $admin->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => $this->ownerRoleId(), 'entity_id' => null]],
        ])->assertSessionHasErrors('assignments');

        $this->assertFalse($admin->fresh()->access()->isOwner);
    }

    public function test_non_owner_admin_cannot_create_an_owner(): void
    {
        $this->actingAs($this->userAdmin())->post(route('admin.users.store'), [
            'name' => 'Sneaky', 'email' => 'sneaky@example.com', 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => $this->ownerRoleId(), 'entity_id' => null]],
        ])->assertSessionHasErrors('assignments');

        $this->assertDatabaseMissing('users', ['email' => 'sneaky@example.com']);
    }

    public function test_non_owner_admin_cannot_change_an_owner_account(): void
    {
        $owner = $this->owner();
        $this->owner();
        $admin = $this->userAdmin();

        $this->actingAs($admin)->get(route('admin.users.edit', $owner))
            ->assertInertia(fn ($page) => $page->where('canEdit', false));

        $this->actingAs($admin)->put(route('admin.users.update', $owner), [
            'name' => $owner->name, 'email' => $owner->email, 'locale' => 'en', 'is_active' => false,
            'assignments' => [],
        ])->assertForbidden();

        $this->actingAs($admin)->post(route('admin.users.password-link', $owner))->assertForbidden();

        $this->assertTrue($owner->fresh()->is_active);
        $this->assertTrue($owner->fresh()->access()->isOwner);
    }

    public function test_non_owner_admin_can_still_manage_regular_users(): void
    {
        $target = User::factory()->create();

        $this->actingAs($this->userAdmin())->put(route('admin.users.update', $target), [
            'name' => 'Renamed', 'email' => $target->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => Role::findByName(SystemRole::Hr)->id]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $target->fresh()->name);
        $this->assertTrue($target->fresh()->can('people.manage'));
    }

    public function test_assignment_without_entity_id_means_all_entities(): void
    {
        $target = User::factory()->create();

        $this->actingAs($this->owner())->put(route('admin.users.update', $target), [
            'name' => $target->name, 'email' => $target->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => Role::findByName(SystemRole::Finance)->id]],
        ])->assertSessionHasNoErrors();

        $this->assertNull($target->roleAssignments()->sole()->entity_id);
    }

    public function test_only_owners_can_map_groups_to_owner(): void
    {
        $admin = $this->userAdmin();

        $this->actingAs($admin)->post(route('admin.sso-mappings.store'), [
            'group' => 'everyone', 'role_id' => $this->ownerRoleId(),
        ])->assertForbidden();

        $mapping = SsoGroupMapping::create(['group' => 'owners', 'role_id' => $this->ownerRoleId()]);
        $this->actingAs($admin)->delete(route('admin.sso-mappings.destroy', $mapping))->assertForbidden();
        $this->assertNotNull($mapping->fresh());

        $this->actingAs($this->owner())->post(route('admin.sso-mappings.store'), [
            'group' => 'everyone', 'role_id' => $this->ownerRoleId(),
        ])->assertSessionHasNoErrors();
    }

    public function test_sso_sync_never_removes_the_last_owner(): void
    {
        $owner = User::factory()->sso('sub-owner')->create();
        $owner->assignRole(SystemRole::Owner, null, RoleSource::Sso);

        app(SyncSsoRoles::class)->handle($owner, []);

        $this->assertTrue($owner->fresh()->access()->isOwner);
        $this->assertDatabaseHas('activity_log', ['event' => 'owner_retained', 'subject_id' => $owner->id]);
    }

    public function test_sso_sync_removes_owner_when_another_owner_exists(): void
    {
        $this->owner();
        $former = User::factory()->sso('sub-former')->create();
        $former->assignRole(SystemRole::Owner, null, RoleSource::Sso);

        app(SyncSsoRoles::class)->handle($former, []);

        $this->assertFalse($former->fresh()->access()->isOwner);
    }

    public function test_seeder_does_not_regrant_a_removed_owner_role(): void
    {
        config(['onse.admin.email' => 'boot@example.com']);
        $this->seed(AdminUserSeeder::class);
        $boot = User::query()->where('email', 'boot@example.com')->sole();
        $this->owner(); // a real owner takes over…

        $boot->roleAssignments()->delete(); // …and removes the bootstrap account's owner role
        $this->seed(AdminUserSeeder::class); // next deploy

        $this->assertFalse($boot->fresh()->access()->isOwner);
    }

    public function test_seeder_restores_an_owner_when_none_exists(): void
    {
        config(['onse.admin.email' => 'boot@example.com']);
        $this->seed(AdminUserSeeder::class);
        $boot = User::query()->where('email', 'boot@example.com')->sole();
        $boot->roleAssignments()->delete();

        $this->seed(AdminUserSeeder::class);

        $this->assertTrue($boot->fresh()->access()->isOwner);
    }
}
