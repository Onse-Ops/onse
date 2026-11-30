<?php

namespace Tests\Feature\Admin;

use App\Enums\RoleSource;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function role(SystemRole $role): int
    {
        return Role::findByName($role)->id;
    }

    public function test_only_user_managers_can_access_user_admin(): void
    {
        $this->get(route('admin.users.index'))->assertRedirect(route('login'));
        $this->actingAs($this->userWithRole(SystemRole::Finance))->get(route('admin.users.index'))->assertForbidden();
        $this->actingAs($this->userWithRole(SystemRole::Employee))->post(route('admin.users.store'), [])->assertForbidden();

        $this->actingAs($this->owner())->get(route('admin.users.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('admin/users/index')->has('users.data', 3));
    }

    public function test_users_can_be_searched_and_filtered(): void
    {
        $owner = $this->owner();
        User::factory()->create(['name' => 'Alice Smith']);
        User::factory()->inactive()->create(['name' => 'Bob Inactive']);

        $this->actingAs($owner)->get(route('admin.users.index', ['search' => 'alice']))
            ->assertInertia(fn ($page) => $page->has('users.data', 1)->where('users.data.0.name', 'Alice Smith'));

        $this->actingAs($owner)->get(route('admin.users.index', ['status' => 'inactive']))
            ->assertInertia(fn ($page) => $page->has('users.data', 1)->where('users.data.0.name', 'Bob Inactive'));
    }

    public function test_owner_can_create_a_user_with_scoped_roles(): void
    {
        Notification::fake();
        $entity = Entity::factory()->create();

        $this->actingAs($this->owner())->post(route('admin.users.store'), [
            'name' => 'New Person',
            'email' => 'New@Example.com',
            'locale' => 'uk',
            'is_active' => true,
            'send_password_link' => true,
            'assignments' => [
                ['role_id' => $this->role(SystemRole::Manager), 'entity_id' => $entity->id],
                ['role_id' => $this->role(SystemRole::Hr), 'entity_id' => null],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $user = User::query()->where('email', 'new@example.com')->firstOrFail();
        $this->assertNull($user->password);
        $this->assertSame('uk', $user->locale);
        $this->assertTrue($user->can('finance.post', $entity));
        $this->assertTrue($user->can('people.manage'));
        Notification::assertSentTo($user, ResetPassword::class);
        $this->assertDatabaseHas('activity_log', ['event' => 'roles_changed', 'subject_id' => $user->id]);
    }

    public function test_owner_role_cannot_be_scoped_to_an_entity(): void
    {
        $entity = Entity::factory()->create();
        $target = User::factory()->create();

        $this->actingAs($this->owner())->put(route('admin.users.update', $target), [
            'name' => $target->name, 'email' => $target->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => $this->role(SystemRole::Owner), 'entity_id' => $entity->id]],
        ])->assertSessionHasErrors('assignments');

        $this->assertSame(0, $target->roleAssignments()->count());
    }

    public function test_the_last_owner_cannot_demote_themselves(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->put(route('admin.users.update', $owner), [
            'name' => $owner->name, 'email' => $owner->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => $this->role(SystemRole::Finance), 'entity_id' => null]],
        ])->assertSessionHasErrors('assignments');

        $this->assertTrue($owner->fresh()->access()->isOwner);
    }

    public function test_deactivating_an_owner_is_refused_when_no_active_owner_would_remain(): void
    {
        // The other owner is already deactivated, so only `$owner` is active.
        $owner = $this->owner();
        $inactiveOwner = User::factory()->owner()->inactive()->create();

        $this->actingAs($owner)->put(route('admin.users.update', $owner), [
            'name' => $owner->name, 'email' => $owner->email, 'locale' => 'en', 'is_active' => false,
            'assignments' => [['role_id' => $this->role(SystemRole::Owner), 'entity_id' => null]],
        ])->assertSessionHasErrors();

        $this->assertTrue($owner->fresh()->is_active);
        $this->assertFalse($inactiveOwner->fresh()->is_active);
    }

    public function test_an_owner_can_be_demoted_while_another_owner_remains(): void
    {
        $first = $this->owner();
        $second = $this->owner();

        $this->actingAs($second)->put(route('admin.users.update', $first), [
            'name' => $first->name, 'email' => $first->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => $this->role(SystemRole::Finance), 'entity_id' => null]],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($first->fresh()->access()->isOwner);
    }

    public function test_users_cannot_deactivate_themselves(): void
    {
        $owner = $this->owner();
        $this->owner(); // so the last-owner rule is not what blocks it

        $this->actingAs($owner)->put(route('admin.users.update', $owner), [
            'name' => $owner->name, 'email' => $owner->email, 'locale' => 'en', 'is_active' => false,
            'assignments' => [['role_id' => $this->role(SystemRole::Owner), 'entity_id' => null]],
        ])->assertSessionHasErrors('is_active');

        $this->assertTrue($owner->fresh()->is_active);
    }

    public function test_manual_edit_keeps_sso_assignments(): void
    {
        $target = User::factory()->sso()->create();
        $target->assignRole(SystemRole::Auditor, null, RoleSource::Sso);

        $this->actingAs($this->owner())->put(route('admin.users.update', $target), [
            'name' => $target->name, 'email' => $target->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [['role_id' => $this->role(SystemRole::Hr), 'entity_id' => null]],
        ])->assertSessionHasNoErrors();

        $sources = $target->roleAssignments()->with('role')->get()->map(fn ($a) => $a->role->name.':'.$a->source->value)->sort()->values()->all();
        $this->assertSame(['auditor:sso', 'hr:manual'], $sources);
    }

    public function test_duplicate_assignments_are_collapsed(): void
    {
        $target = User::factory()->create();

        $this->actingAs($this->owner())->put(route('admin.users.update', $target), [
            'name' => $target->name, 'email' => $target->email, 'locale' => 'en', 'is_active' => true,
            'assignments' => [
                ['role_id' => $this->role(SystemRole::Hr), 'entity_id' => null],
                ['role_id' => $this->role(SystemRole::Hr), 'entity_id' => null],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $target->roleAssignments()->count());
    }

    public function test_email_must_be_unique(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->actingAs($this->owner())->post(route('admin.users.store'), [
            'name' => 'X', 'email' => 'TAKEN@example.com', 'locale' => 'en', 'is_active' => true, 'assignments' => [],
        ])->assertSessionHasErrors('email');
    }

    public function test_edit_page_separates_manual_and_sso_roles(): void
    {
        $target = User::factory()->sso()->create();
        $target->assignRole(SystemRole::Hr);
        $target->assignRole(SystemRole::Auditor, null, RoleSource::Sso);

        $this->actingAs($this->owner())->get(route('admin.users.edit', $target))
            ->assertInertia(fn ($page) => $page->component('admin/users/form')
                ->has('user.assignments', 1)
                ->has('user.ssoAssignments', 1)
                ->where('user.ssoLinked', true));
    }

    public function test_password_link_can_be_sent(): void
    {
        Notification::fake();
        $target = User::factory()->create();

        $this->actingAs($this->owner())->post(route('admin.users.password-link', $target))->assertRedirect();

        Notification::assertSentTo($target, ResetPassword::class);
    }
}
