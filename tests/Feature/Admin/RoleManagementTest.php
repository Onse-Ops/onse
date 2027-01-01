<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\SsoGroupMapping;
use App\Models\User;
use App\Modules\Edition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_roles_index_lists_system_roles(): void
    {
        $this->actingAs($this->owner())->get(route('admin.roles.index'))
            ->assertInertia(fn ($page) => $page->component('admin/roles/index')->has('roles', count(Edition::Business->systemRoles())));
    }

    public function test_custom_role_can_be_created_with_permissions(): void
    {
        $this->actingAs($this->owner())->post(route('admin.roles.store'), [
            'name' => 'treasury',
            'label' => 'Treasury',
            'description' => 'Wallets only',
            'permissions' => ['wallets.view', 'wallets.manage', 'not.a.permission'],
        ])->assertSessionHasErrors('permissions.2');

        $this->actingAs($this->owner())->post(route('admin.roles.store'), [
            'name' => 'treasury',
            'label' => 'Treasury',
            'permissions' => ['wallets.view', 'wallets.manage'],
        ])->assertSessionHasNoErrors();

        $role = Role::findByName('treasury');
        $this->assertSame(['wallets.manage', 'wallets.view'], $role->permissions());
        $this->assertFalse($role->is_system);
    }

    public function test_role_key_must_be_a_slug(): void
    {
        $this->actingAs($this->owner())->post(route('admin.roles.store'), [
            'name' => 'Bad Name', 'label' => 'Bad', 'permissions' => [],
        ])->assertSessionHasErrors('name');
    }

    public function test_updating_permissions_changes_access_and_is_audited(): void
    {
        $finance = $this->userWithRole(SystemRole::Finance);
        $role = Role::findByName(SystemRole::Finance);

        $this->actingAs($this->owner())->put(route('admin.roles.update', $role), [
            'label' => 'Finance team',
            'permissions' => ['finance.view'],
        ])->assertSessionHasNoErrors();

        $finance = User::find($finance->id);
        $this->assertTrue($finance->can('finance.view'));
        $this->assertFalse($finance->can('finance.post'));
        $this->assertSame('finance', $role->fresh()->name, 'key is immutable');
        $this->assertDatabaseHas('activity_log', ['event' => 'permissions_changed', 'subject_id' => $role->id]);
    }

    public function test_owner_role_never_stores_permissions(): void
    {
        $role = Role::findByName(SystemRole::Owner);

        $this->actingAs($this->owner())->put(route('admin.roles.update', $role), [
            'label' => 'Owner', 'permissions' => ['finance.view'],
        ]);

        $this->assertSame([], $role->permissions());
    }

    public function test_system_roles_cannot_be_deleted(): void
    {
        $role = Role::findByName(SystemRole::Auditor);

        $this->actingAs($this->owner())->delete(route('admin.roles.destroy', $role))->assertSessionHasErrors('role');

        $this->assertNotNull($role->fresh());
    }

    public function test_roles_in_use_cannot_be_deleted(): void
    {
        $role = Role::create(['name' => 'temp', 'label' => 'Temp']);
        SsoGroupMapping::create(['group' => 'g', 'role_id' => $role->id]);

        $this->actingAs($this->owner())->delete(route('admin.roles.destroy', $role))->assertSessionHasErrors('role');
        $this->assertNotNull($role->fresh());

        SsoGroupMapping::query()->delete();
        $this->actingAs($this->owner())->delete(route('admin.roles.destroy', $role))->assertRedirect(route('admin.roles.index'));
        $this->assertNull($role->fresh());
    }

    public function test_non_admins_cannot_manage_roles(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->get(route('admin.roles.index'))->assertForbidden();
    }
}
