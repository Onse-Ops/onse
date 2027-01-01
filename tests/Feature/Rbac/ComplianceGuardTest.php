<?php

namespace Tests\Feature\Rbac;

use App\Compliance\ComplianceSettings;
use App\Enums\Permission;
use App\Enums\RoleSource;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\Role;
use App\Models\SsoGroupMapping;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Managing users is not enough to hand out access to compliance files. */
class ComplianceGuardTest extends TestCase
{
    use RefreshDatabase;

    private Entity $a;

    private Entity $b;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = Entity::factory()->create();
        $this->b = Entity::factory()->create();
        $this->admin = User::factory()->withRole($this->newRole('admin', ['users.manage']))->create();
    }

    /** @param list<string> $permissions */
    private function newRole(string $name, array $permissions): Role
    {
        $role = Role::create(['name' => $name, 'label' => $name]);
        $role->syncPermissions($permissions);

        return $role;
    }

    private function id(SystemRole $role): int
    {
        return Role::findByName($role)->id;
    }

    /**
     * @param  list<array{role_id: int, entity_id: int|null}>  $assignments
     * @param  array<string, mixed>  $fields
     */
    private function save(User $actor, User $user, array $assignments, array $fields = []): TestResponse
    {
        $user = $user->fresh();

        return $this->actingAs($actor->fresh())->put(route('admin.users.update', $user), [
            'name' => $user->name, 'email' => $user->email, 'locale' => 'en', 'is_active' => $user->is_active, 'assignments' => $assignments, ...$fields,
        ]);
    }

    #[DataProvider('complianceRoles')]
    public function test_a_role_with_compliance_takes_the_same_access(SystemRole $role): void
    {
        $user = User::factory()->create();
        $give = [['role_id' => $this->id($role), 'entity_id' => $this->a->id]];

        // To someone else, to themselves, and to a new account.
        $this->save($this->admin, $user, $give)->assertSessionHasErrors('assignments');
        $this->save($this->admin, $this->admin, [...$give, ['role_id' => Role::findByName('admin')->id, 'entity_id' => null]])->assertSessionHasErrors('assignments');
        $this->post(route('admin.users.store'), ['name' => 'N', 'email' => 'n@example.com', 'locale' => 'en', 'is_active' => true, 'assignments' => $give])->assertSessionHasErrors('assignments');
        $this->assertDatabaseMissing('users', ['email' => 'n@example.com']);
        $this->assertFalse($user->fresh()->access()->can(Permission::ComplianceView, $this->a));
        $this->assertFalse($this->admin->fresh()->access()->can(Permission::ComplianceView, $this->a));

        // Held in one company: given there only.
        $this->admin->assignRole(SystemRole::Compliance, $this->a);
        $this->save($this->admin, $user, $give)->assertSessionHasNoErrors();
        $this->assertTrue($user->fresh()->access()->can(Permission::ComplianceView, $this->a));
        $this->save($this->admin, $user, [['role_id' => $this->id($role), 'entity_id' => $this->b->id]])->assertSessionHasErrors('assignments');
        $this->save($this->admin, $user, [['role_id' => $this->id($role), 'entity_id' => null]])->assertSessionHasErrors('assignments');
        $this->save($this->owner(), $user, [['role_id' => $this->id($role), 'entity_id' => null]])->assertSessionHasNoErrors();
    }

    /** @return array<string, array{SystemRole}> */
    public static function complianceRoles(): array
    {
        return ['compliance' => [SystemRole::Compliance], 'finance contains it too' => [SystemRole::Finance]];
    }

    public function test_other_changes_stay_possible(): void
    {
        $user = User::factory()->create();
        $finance = $this->id(SystemRole::Finance);
        $hr = ['role_id' => $this->id(SystemRole::Hr), 'entity_id' => null];
        $this->save($this->admin, $user, [$hr], ['email' => 'free@example.com'])->assertSessionHasNoErrors();

        // What they have may stay, be narrowed or be taken away, not come back.
        $user->assignRole(SystemRole::Finance);
        $this->save($this->admin, $user, [$hr, ['role_id' => $finance, 'entity_id' => null]], ['name' => 'Renamed'])->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $user->fresh()->name);
        $this->save($this->admin, $user, [['role_id' => $finance, 'entity_id' => $this->a->id]])->assertSessionHasNoErrors();
        $this->save($this->admin, $user, [['role_id' => $finance, 'entity_id' => $this->b->id]])->assertSessionHasErrors('assignments');
        $this->save($this->admin, $user, [$hr])->assertSessionHasNoErrors();
        $this->save($this->admin, $user, [['role_id' => $finance, 'entity_id' => $this->a->id]])->assertSessionHasErrors('assignments');
    }

    public function test_a_role_from_sso_cannot_be_made_permanent(): void
    {
        $user = User::factory()->create();
        $user->assignRole(SystemRole::Compliance, $this->a, RoleSource::Sso);

        $this->save($this->admin, $user, [])->assertSessionHasNoErrors();
        $this->save($this->admin, $user, [['role_id' => $this->id(SystemRole::Compliance), 'entity_id' => $this->a->id]])->assertSessionHasErrors('assignments');
    }

    public function test_the_login_of_someone_with_compliance_access_cannot_be_taken_over(): void
    {
        $byRole = User::factory()->withRole(SystemRole::Compliance, $this->a)->create();
        $director = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $director->id]);
        // Not in office yet: the login would get the access later.
        $this->a->officers()->create(['person_id' => $person->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => now()->addMonth()->toDateString()]);

        foreach ([$byRole, $director] as $user) {
            $keep = $user->roleAssignments()->get(['role_id', 'entity_id'])->map->only(['role_id', 'entity_id'])->all();
            $old = $user->email;
            $mail = ['email' => "other{$user->id}@example.com"];

            $this->save($this->admin, $user, $keep, $mail)->assertSessionHasErrors('email');
            // Taking the role away in the same step doesn't help: it may come from elsewhere.
            $this->save($this->admin, $user, [], $mail)->assertSessionHasErrors('email');
            $this->assertSame($old, $user->fresh()->email);
            // Shutting someone out is always possible, letting them back in is not.
            $this->save($this->admin, $user, $keep, ['is_active' => false])->assertSessionHasNoErrors();
            $this->save($this->admin, $user, $keep, $mail)->assertSessionHasErrors('email');
            $this->save($this->admin, $user, $keep, ['is_active' => true])->assertSessionHasErrors('is_active');
            $this->assertFalse($user->fresh()->is_active);

            $peer = User::factory()->withRole(Role::findByName('admin'))->withRole(SystemRole::Compliance, $this->a)->create();
            $this->save($peer, $user, $keep, [...$mail, 'is_active' => true])->assertSessionHasNoErrors();
            $this->assertSame($mail['email'], $user->fresh()->email);
        }
    }

    public function test_compliance_is_added_to_a_role_only_by_someone_who_has_it_everywhere(): void
    {
        $role = Role::findByName('admin');
        $put = fn (User $by, array $permissions) => $this->actingAs($by->fresh())->put(route('admin.roles.update', $role), ['label' => 'Admin', 'permissions' => $permissions]);

        $put($this->admin, ['users.manage', 'compliance.view'])->assertSessionHasErrors('permissions');
        $this->post(route('admin.roles.store'), ['name' => 'kyc', 'label' => 'KYC', 'permissions' => ['compliance.manage']])->assertSessionHasErrors('permissions');
        $this->assertNull(Role::query()->firstWhere('name', 'kyc'));
        $this->admin->assignRole(SystemRole::Compliance, $this->a);
        $put($this->admin, ['users.manage', 'compliance.view'])->assertSessionHasErrors('permissions');
        $this->assertSame(['users.manage'], $role->permissions());

        $put($this->owner(), ['users.manage', 'compliance.view'])->assertSessionHasNoErrors();
        // Having it, the role can be edited, and compliance removed.
        $plain = User::factory()->withRole($this->newRole('plain', ['users.manage']))->create();
        $put($plain, ['users.manage', 'compliance.view', 'people.view'])->assertSessionHasNoErrors();
        $put($plain, ['users.manage'])->assertSessionHasNoErrors();
    }

    public function test_an_sso_group_is_mapped_to_compliance_only_by_someone_who_has_it(): void
    {
        $map = fn (?int $entityId) => $this->actingAs($this->admin->fresh())->post(route('admin.sso-mappings.store'), ['group' => 'kyc', 'role_id' => $this->id(SystemRole::Compliance), 'entity_id' => $entityId]);

        $map($this->a->id)->assertSessionHasErrors('role_id');
        $this->admin->assignRole(SystemRole::Compliance, $this->a);
        $map(null)->assertSessionHasErrors('role_id');
        $this->assertSame(0, SsoGroupMapping::query()->count());
        $map($this->a->id)->assertSessionHasNoErrors();
        $this->post(route('admin.sso-mappings.store'), ['group' => 'hr', 'role_id' => $this->id(SystemRole::Hr), 'entity_id' => null])->assertSessionHasNoErrors();
    }

    public function test_the_rule_holds_while_the_module_is_off(): void
    {
        Settings::set(Modules::KEY, [Module::Compliance->value => false]);
        $this->app->forgetScopedInstances();
        $user = User::factory()->create();

        // It would work once the module is turned on.
        $this->save($this->admin, $user, [['role_id' => $this->id(SystemRole::Compliance), 'entity_id' => null]])->assertSessionHasErrors('assignments');
        $this->admin->assignRole(SystemRole::Compliance);
        $this->save($this->admin, $user, [['role_id' => $this->id(SystemRole::Compliance), 'entity_id' => null]])->assertSessionHasNoErrors();
    }

    public function test_a_deactivated_owner_is_still_changed_only_by_owners(): void
    {
        $former = $this->owner();
        $keep = [['role_id' => $this->id(SystemRole::Owner), 'entity_id' => null]];
        $owner = $this->owner();
        $this->save($owner, $former, $keep, ['is_active' => false])->assertSessionHasNoErrors();

        $this->save($this->admin, $former, $keep, ['email' => 'mine@example.com', 'is_active' => true])->assertForbidden();
        $this->actingAs($this->admin->fresh())->post(route('admin.users.password-link', $former))->assertForbidden();
        $this->get(route('admin.users.edit', $former))->assertInertia(fn ($page) => $page->where('canEdit', false));
        $this->assertFalse($former->fresh()->is_active);
        $this->save($owner, $former, $keep, ['is_active' => true])->assertSessionHasNoErrors();
    }

    public function test_a_login_that_opens_someones_compliance_files_is_protected_too(): void
    {
        $owner = Person::factory()->create(['email' => 'holder@example.com']);
        $login = User::factory()->create(['email' => 'holder@example.com']);
        $link = fn (User $by, ?int $userId) => $this->actingAs($by->fresh())->put(route('persons.update', $owner), ['legal_name' => $owner->legal_name, 'email' => $owner->email, 'user_id' => $userId]);
        $hr = User::factory()->withRole($this->newRole('hr-admin', ['users.manage', 'people.view', 'people.manage']))->create();

        // An identity paper is no compliance-only file: nothing changes.
        $paper = $this->paper($owner, 'passport', null);
        $link($hr, $login->id)->assertSessionHasNoErrors();
        $this->save($this->admin, $login, [], ['email' => 'moved@example.com'])->assertSessionHasNoErrors();
        $link($hr, null)->assertSessionHasNoErrors();
        $this->save($this->admin, $login, [], ['email' => 'holder@example.com'])->assertSessionHasNoErrors();

        foreach ([['source_of_funds', null], ['passport', $this->a->id]] as [$type, $entityId]) {
            $paper->delete();
            $paper = $this->paper($owner, $type, $entityId);

            $link($hr, $login->id)->assertSessionHasErrors('user_id');
            event(new Login('web', $login->fresh(), false));
            $this->assertNull($owner->refresh()->user_id, 'nor by signing in with the same email');

            $link($this->owner(), $login->id)->assertSessionHasNoErrors();
            $this->save($this->admin, $login, [], ['email' => 'mine@example.com'])->assertSessionHasErrors('email');
            // Editing the person with the same login, and unlinking, go on.
            $link($hr, $login->id)->assertSessionHasNoErrors();
            $link($hr, null)->assertSessionHasNoErrors();
        }

        // Kept for company A: compliance there is enough, elsewhere it is not.
        $elsewhere = User::factory()->withRole(Role::findByName('hr-admin'))->withRole(SystemRole::Compliance, $this->b)->create();
        $link($elsewhere, $login->id)->assertSessionHasErrors('user_id');
        $here = User::factory()->withRole(Role::findByName('hr-admin'))->withRole(SystemRole::Compliance, $this->a)->create();
        $link($here, $login->id)->assertSessionHasNoErrors();
    }

    public function test_a_directors_login_is_protected_while_directors_get_no_access_and_needs_both_rights(): void
    {
        $login = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $login->id]);
        $this->a->officers()->create(['person_id' => $person->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $half = User::factory()->withRole($this->newRole('half', ['users.manage', 'compliance.manage']))->create();
        $this->save($half, $login, [], ['email' => 'mine@example.com'])->assertSessionHasErrors('email');

        ComplianceSettings::save([...ComplianceSettings::all(), 'directors_manage' => false]);
        $this->save($this->admin, $login, [], ['email' => 'mine@example.com'])->assertSessionHasErrors('email');
    }

    public function test_someone_who_becomes_an_owner_meanwhile_is_protected(): void
    {
        $user = User::factory()->create();
        $old = $user->email;
        $raced = false;
        // The lock is taken after the first check: they become an owner in between.
        Role::retrieved(function (Role $role) use (&$raced, $user) {
            if (! $raced && $role->isOwner()) {
                $raced = true;
                $user->assignRole(SystemRole::Owner, null, RoleSource::Sso);
            }
        });

        $this->save($this->admin, $user, [], ['email' => 'mine@example.com'])->assertForbidden();
        $this->assertTrue($raced);
        $this->assertSame($old, $user->fresh()->email);
    }

    public function test_general_files_of_someone_no_longer_a_party_are_opened_by_owners_only(): void
    {
        $former = Person::factory()->create();
        $this->paper($former, 'source_of_funds', null);
        $login = User::factory()->create();
        $global = User::factory()->withRole($this->newRole('kyc-admin', ['users.manage', 'people.view', 'people.manage', 'compliance.view', 'compliance.manage']))->create();
        $link = fn (User $by) => $this->actingAs($by->fresh())->put(route('persons.update', $former), ['legal_name' => $former->legal_name, 'user_id' => $login->id]);

        $link($global)->assertSessionHasErrors('user_id');
        $link($this->owner())->assertSessionHasNoErrors();
    }

    private function paper(Person $person, string $type, ?int $entityId): PersonDocument
    {
        $paper = new PersonDocument;
        $paper->forceFill(['person_id' => $person->id, 'entity_id' => $entityId, 'type' => $type, 'path' => 'x/'.uniqid(), 'original_name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 1])->save();

        return $paper;
    }
}
