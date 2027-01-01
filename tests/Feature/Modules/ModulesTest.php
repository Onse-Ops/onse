<?php

namespace Tests\Feature\Modules;

use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Integrations\Integrations;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModulesTest extends TestCase
{
    use RefreshDatabase;

    private function turn(Module $module, bool $on, ?User $by = null): void
    {
        app(Modules::class)->set($module, $on, $by ?? $this->owner());
    }

    private function roleWith(string ...$permissions): Role
    {
        $role = Role::create(['name' => 'custom', 'label' => 'Custom']);
        $role->syncPermissions(array_values($permissions));

        return $role;
    }

    public function test_everything_is_on_until_someone_chooses(): void
    {
        $this->assertSame(Module::cases(), Modules::enabled());
        $this->assertNull(Settings::get(Modules::KEY));
    }

    public function test_requirements_have_no_cycles(): void
    {
        $visit = function (Module $m, array $path) use (&$visit): void {
            $this->assertNotContains($m, $path, "{$m->value} needs itself");
            foreach ($m->requires() as $needed) {
                $visit($needed, [...$path, $m]);
            }
        };
        foreach (Module::cases() as $module) {
            $visit($module, []);
        }
    }

    /** A new permission group must be put in a module or named core here. */
    public function test_every_permission_group_is_core_or_in_a_module(): void
    {
        $core = ['entities', 'finance', 'people', 'reports', 'audit', 'users', 'settings'];
        foreach (Permission::cases() as $permission) {
            $this->assertSame(in_array($permission->group(), $core, true), $permission->module() === null, $permission->value);
        }
    }

    /** @return array<string, array{Module}> */
    public static function modulesWithPermissions(): array
    {
        $out = [];
        foreach (Module::cases() as $m) {
            if ($m->permissions() !== []) {
                $out[$m->value] = [$m];
            }
        }

        return $out;
    }

    #[DataProvider('modulesWithPermissions')]
    public function test_nobody_holds_the_permissions_of_a_module_that_is_off(Module $module): void
    {
        $entity = Entity::factory()->create();
        $names = array_map(fn (Permission $p) => $p->value, $module->permissions());
        $role = $this->roleWith('finance.view', ...$names);
        $users = ['owner' => $this->owner(), 'global' => User::factory()->withRole($role)->create(), 'entity' => User::factory()->withRole($role, $entity)->create()];
        foreach ($module->requiredBy() as $dependent) {
            $this->turn($dependent, false);
        }

        $this->turn($module, false);
        foreach ($users as $who => $user) {
            foreach ($module->permissions() as $p) {
                $this->assertFalse($user->can($p->value, $entity), "$who can $p->value");
                $this->assertFalse($user->can($p->value), "$who can $p->value globally");
                $this->assertFalse(Gate::forUser($user)->allows($p->value, $entity));
                $this->assertFalse($user->access()->canAnywhere($p));
                $this->assertSame([], $user->access()->entityIdsWith($p));
                $this->assertFalse($user->access()->toNavigationFlags()[$p->value]);
                $this->assertSame(0, Entity::query()->accessibleBy($user, $p)->count());
            }
            $this->assertTrue($user->can('finance.view', $entity), "$who keeps the rest");
        }

        $this->turn($module, true);
        foreach ($users as $who => $user) {
            foreach ($module->permissions() as $p) {
                $this->assertTrue($user->can($p->value, $entity), "$who gets $p->value back");
            }
        }
    }

    public function test_a_disabled_module_refuses_an_owner_on_its_pages(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->get(route('payroll.index'))->assertOk();

        $this->turn(Module::Payroll, false, $owner);

        $this->actingAs($owner)->get(route('payroll.index'))->assertForbidden();
    }

    public function test_only_an_owner_switches_modules(): void
    {
        $admin = User::factory()->withRole($this->roleWith('settings.manage', 'users.manage'))->create();

        try {
            $this->turn(Module::Equity, false, $admin);
            $this->fail('A non-owner switched a module.');
        } catch (AuthorizationException) {
            $this->assertTrue(Modules::on(Module::Equity));
        }
    }

    public function test_a_module_cannot_lose_what_it_needs(): void
    {
        try {
            $this->turn(Module::Employment, false);
            $this->fail('Employment went off under payroll.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Payroll', $e->getMessage());
        }

        $this->turn(Module::Payroll, false);
        $this->turn(Module::Employment, false);

        try {
            $this->turn(Module::Payroll, true);
            $this->fail('Payroll came on without employment.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Employment', $e->getMessage());
        }
    }

    public function test_a_module_is_off_when_what_it_needs_is_off(): void
    {
        // As if written past Modules::set.
        Settings::set(Modules::KEY, ['structure' => false, 'compliance' => true]);

        $this->assertFalse(Modules::on(Module::Compliance));

        // Turned off itself, it stays off when structure comes back.
        $this->turn(Module::Compliance, false);
        $this->turn(Module::Structure, true);
        $this->assertFalse(Modules::on(Module::Compliance));
    }

    public function test_switching_is_audited_once_and_keeps_unknown_modules(): void
    {
        Settings::set(Modules::KEY, ['from_the_future' => false, 'broken' => 'yes']);

        $this->turn(Module::Equity, false);
        $this->turn(Module::Equity, false);

        $this->assertEquals(['from_the_future' => false, 'equity' => false], Settings::get(Modules::KEY));
        $this->assertSame(1, DB::table('activity_log')->where('event', 'module_turned_off')->where('area', 'admin')->count());
    }

    public function test_saving_a_role_keeps_grants_of_a_module_that_is_off(): void
    {
        $owner = $this->owner();
        $role = $this->roleWith('finance.view', 'payroll.view', 'payroll.pay');
        $this->turn(Module::Payroll, false, $owner);

        $this->actingAs($owner)->get(route('admin.roles.edit', $role))->assertInertia(fn ($page) => $page
            ->where('catalogue', fn ($groups) => ! collect($groups)->contains('group', 'payroll') && collect($groups)->contains('group', 'finance')));

        // What the form sends: without the hidden ones, or with a hidden one it didn't have.
        $this->actingAs($owner)->put(route('admin.roles.update', $role), ['label' => 'Custom', 'permissions' => ['finance.view', 'finance.post', 'payroll.approve']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['finance.post', 'finance.view', 'payroll.pay', 'payroll.view'], $role->permissions());
    }

    public function test_a_director_gets_nothing_from_compliance_while_it_is_off(): void
    {
        $entity = Entity::factory()->create();
        $user = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $user->id]);
        EntityOfficer::query()->create(['entity_id' => $entity->id, 'person_id' => $person->id, 'role' => OfficerRole::Director->value, 'effective_from' => '2020-01-01']);
        $this->assertTrue($user->fresh()->can('entities.view', $entity));

        $this->turn(Module::Compliance, false);

        $this->assertFalse($user->fresh()->can('compliance.view', $entity));
        $this->assertFalse($user->fresh()->can('entities.view', $entity));
    }

    public function test_appointing_a_director_with_a_login_needs_the_grant_even_while_compliance_is_off(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create();
        $manager = User::factory()->withRole($this->roleWith('entities.view', 'entities.manage'))->create();
        $person = Person::factory()->create(['user_id' => $manager->id]);
        $this->turn(Module::Compliance, false, $owner);
        $director = ['person_id' => $person->id, 'role' => OfficerRole::Director->value, 'can_sign' => false, 'effective_from' => '2026-01-01'];

        // Otherwise they would read compliance files once it is turned on.
        $this->actingAs($manager)->post(route('holding.entities.officers.store', $entity), $director)->assertSessionHasErrors('person_id');
        $this->assertSame(0, $entity->officers()->count());

        $this->actingAs($owner)->post(route('holding.entities.officers.store', $entity), $director)->assertSessionHasNoErrors();
        $this->assertSame(1, $entity->officers()->count());
    }

    public function test_integrations_hand_out_only_what_was_granted_even_if_it_is_off(): void
    {
        $owner = $this->owner();
        $finance = $this->userWithRole(SystemRole::Finance);
        $noWallets = User::factory()->withRole($this->roleWith('settings.manage', 'entities.view', 'finance.view', 'budget.view', 'reports.consolidated'))->create();
        $this->turn(Module::Crypto, false, $owner);

        foreach ([$owner, $finance] as $i => $by) {
            [$integration] = app(Integrations::class)->create("Reader $i", ['read'], null, 30, $by);
            $service = $integration->user->fresh();
            $this->assertTrue($service->can('finance.view'));
            $this->assertFalse($service->can('wallets.view'));
        }

        // It would work as soon as crypto is turned on.
        $this->expectException(ValidationException::class);
        app(Integrations::class)->create('Too much', ['read'], null, 30, $noWallets);
    }
}
