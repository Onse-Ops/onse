<?php

namespace Tests\Feature\Rbac;

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class UserAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_owner_can_do_everything(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create();

        foreach (Permission::cases() as $permission) {
            $this->assertTrue($owner->can($permission->value), $permission->value);
            $this->assertTrue($owner->can($permission->value, $entity), $permission->value);
        }

        $this->assertNull($owner->access()->entityIdsWith(Permission::FinanceView));
    }

    public function test_global_role_applies_in_every_entity(): void
    {
        $user = $this->userWithRole(SystemRole::Finance);
        [$a, $b] = Entity::factory()->count(2)->create();

        $this->assertTrue($user->can('finance.post', $a));
        $this->assertTrue($user->can('finance.post', $b));
        $this->assertTrue($user->can('finance.post'));
        $this->assertFalse($user->can('people.manage', $a));
        $this->assertFalse($user->can('users.manage'));
    }

    public function test_entity_role_applies_only_in_that_entity(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $user = $this->userWithRole(SystemRole::Manager, $a);

        $this->assertTrue($user->can('finance.post', $a));
        $this->assertTrue($user->can('finance.post', $a->id));
        $this->assertFalse($user->can('finance.post', $b));
        $this->assertFalse($user->can('finance.post'), 'no global grant without entity');
        $this->assertTrue($user->access()->canAnywhere(Permission::FinancePost));
        $this->assertSame([$a->id], $user->access()->entityIdsWith(Permission::FinancePost));
        $this->assertSame([], $user->access()->entityIdsWith(Permission::PeopleManage));
    }

    public function test_entity_assignment_never_grants_global_only_permissions(): void
    {
        $entity = Entity::factory()->create();
        $role = Role::create(['name' => 'local-admin', 'label' => 'Local admin']);
        $role->syncPermissions(['users.manage', 'audit.view', 'finance.view']);

        $user = User::factory()->create();
        $user->assignRole($role, $entity);

        $this->assertTrue($user->can('finance.view', $entity));
        $this->assertFalse($user->can('users.manage'));
        $this->assertFalse($user->can('users.manage', $entity));
        $this->assertFalse($user->access()->canAnywhere(Permission::AuditView));
    }

    public function test_owner_role_scoped_to_an_entity_is_not_super_admin(): void
    {
        $entity = Entity::factory()->create();
        $user = User::factory()->create();
        $user->assignRole(SystemRole::Owner, $entity);

        $this->assertFalse($user->access()->isOwner);
        $this->assertFalse($user->can('users.manage'));
    }

    public function test_inactive_users_have_no_permissions(): void
    {
        $user = User::factory()->inactive()->owner()->create();

        $this->assertFalse($user->fresh()->can('finance.view'));
        $this->assertFalse($user->fresh()->access()->isOwner);
    }

    public function test_permissions_from_several_roles_combine(): void
    {
        $entity = Entity::factory()->create();
        $user = User::factory()->withRole(SystemRole::Hr)->withRole(SystemRole::Manager, $entity)->create();

        $this->assertTrue($user->can('people.manage', $entity));
        $this->assertTrue($user->can('finance.post', $entity));
        $this->assertFalse($user->can('finance.post'));
    }

    public function test_unknown_abilities_are_denied_for_non_owners(): void
    {
        $user = $this->userWithRole(SystemRole::Finance);

        $this->assertFalse(Gate::forUser($user)->allows('something.else'));
    }

    public function test_navigation_flags_reflect_access(): void
    {
        $entity = Entity::factory()->create();
        $user = $this->userWithRole(SystemRole::Auditor, $entity);

        $flags = $user->access()->toNavigationFlags();

        $this->assertTrue($flags['finance.view']);
        $this->assertFalse($flags['audit.view'], 'audit.view is global-only');
        $this->assertFalse($flags['finance.post']);
    }

    public function test_assigning_the_same_role_twice_is_idempotent(): void
    {
        $user = User::factory()->create();
        $user->assignRole(SystemRole::Finance);
        $user->assignRole(SystemRole::Finance);

        $this->assertSame(1, $user->roleAssignments()->count());
    }
}
