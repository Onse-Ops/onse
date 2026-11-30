<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PersonTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_can_add_and_edit_people(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Hr));

        $this->post(route('persons.store'), [
            'legal_name' => 'Jane Example', 'email' => 'JANE@example.com', 'citizenship' => 'pt',
            'date_of_birth' => '1990-05-01', 'tax_id' => 'PT123', 'address' => 'Rua 1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $person = Person::query()->sole();
        $this->assertSame('jane@example.com', $person->email);
        $this->assertSame('PT', $person->citizenship);
        $this->assertSame('PT123', $person->tax_id);

        $this->put(route('persons.update', $person), ['legal_name' => 'Jane Renamed', 'preferred_name' => 'J'])->assertSessionHasNoErrors();
        $this->assertSame('J', $person->fresh()->displayName());
    }

    public function test_personal_identifiers_are_encrypted_and_never_audited(): void
    {
        $this->actingAs($this->owner());
        $this->post(route('persons.store'), ['legal_name' => 'Secret', 'tax_id' => 'TAX-999', 'date_of_birth' => '1980-01-01', 'address' => 'Hidden st']);

        $row = DB::table('persons')->sole();
        $this->assertStringNotContainsString('TAX-999', (string) $row->tax_id);
        $this->assertStringNotContainsString('1980-01-01', (string) $row->date_of_birth);
        $this->assertStringNotContainsString('Hidden', (string) $row->address);

        $log = Activity::query()->where('subject_type', (new Person)->getMorphClass())->sole();
        $this->assertStringNotContainsString('TAX-999', json_encode($log->attribute_changes));
    }

    public function test_viewers_do_not_receive_personal_identifiers(): void
    {
        $person = Person::factory()->create(['tax_id' => 'TAX-1']);

        $this->actingAs($this->userWithRole(SystemRole::Auditor))->get(route('persons.show', $person))
            ->assertInertia(fn ($page) => $page->missing('person.tax_id')->missing('person.date_of_birth')->missing('person.address')->where('canManage', false));

        $this->actingAs($this->userWithRole(SystemRole::Hr))->get(route('persons.show', $person))
            ->assertInertia(fn ($page) => $page->where('person.tax_id', 'TAX-1'));
    }

    public function test_directory_is_scoped_by_entity_connections(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $inA = Person::factory()->create();
        $inB = Person::factory()->create();
        Engagement::query()->create(['person_id' => $inA->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        Engagement::query()->create(['person_id' => $inB->id, 'entity_id' => $b->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $manager = $this->userWithRole(SystemRole::Manager, $a); // people.view in A

        $this->actingAs($manager)->get(route('persons.index'))->assertInertia(fn ($p) => $p->has('persons.data', 1)->where('persons.data.0.id', $inA->id));
        $this->actingAs($manager)->get(route('persons.show', $inA))->assertOk();
        $this->actingAs($manager)->get(route('persons.show', $inB))->assertForbidden();

        $this->actingAs($this->userWithRole(SystemRole::Auditor))->post(route('persons.store'), ['legal_name' => 'X'])->assertForbidden();
        $this->actingAs($this->userWithRole(SystemRole::Employee))->get(route('persons.index'))->assertForbidden();
    }

    public function test_referenced_people_are_archived_not_deleted(): void
    {
        $this->actingAs($this->owner());
        $person = Person::factory()->create();
        EntityOfficer::create(['entity_id' => Entity::factory()->create()->id, 'person_id' => $person->id, 'role' => 'director', 'effective_from' => '2024-01-01']);

        $this->delete(route('persons.destroy', $person))->assertSessionHasErrors('person');
        $this->assertNotNull($person->fresh());

        $this->post(route('persons.archive', $person));
        $this->assertNotNull($person->fresh()->archived_at);
        $this->get(route('persons.index'))->assertInertia(fn ($p) => $p->has('persons.data', 0));
        $this->get(route('persons.index', ['archived' => 1]))->assertInertia(fn ($p) => $p->has('persons.data', 1));

        $this->post(route('persons.archive', $person));
        $this->assertNull($person->fresh()->archived_at);

        $free = Person::factory()->create();
        $this->delete(route('persons.destroy', $free))->assertRedirect(route('persons.index'));
        $this->assertNull($free->fresh());
    }

    public function test_lookup_is_available_to_entity_managers_and_returns_names_only(): void
    {
        $entity = Entity::factory()->create();
        Person::factory()->create(['legal_name' => 'Anna Alpha', 'tax_id' => 'SECRET']);
        Person::factory()->archived()->create(['legal_name' => 'Anna Archived']);
        $role = Role::create(['name' => 'ea', 'label' => 'EA']);
        $role->syncPermissions(['entities.view', 'entities.manage']);
        $manager = User::factory()->withRole($role, $entity)->create();

        $response = $this->actingAs($manager)->getJson(route('persons.lookup', ['q' => 'anna']))->assertOk();
        $response->assertJsonCount(1)->assertJsonPath('0.name', 'Anna Alpha');
        $this->assertStringNotContainsString('SECRET', $response->getContent());

        $this->actingAs($this->userWithRole(SystemRole::Employee))->getJson(route('persons.lookup'))->assertForbidden();
    }

    public function test_only_user_managers_link_logins(): void
    {
        $login = User::factory()->create();
        $hr = $this->userWithRole(SystemRole::Hr);

        $this->actingAs($hr)->post(route('persons.store'), ['legal_name' => 'P', 'user_id' => $login->id]);
        $this->assertNull(Person::query()->sole()->user_id);

        $this->actingAs($this->owner())->put(route('persons.update', Person::query()->sole()), ['legal_name' => 'P', 'user_id' => $login->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($login->id, Person::query()->sole()->user_id);

        // A login can belong to one person only.
        $this->actingAs($this->owner())->post(route('persons.store'), ['legal_name' => 'Q', 'user_id' => $login->id])
            ->assertSessionHasErrors('user_id');
    }

    public function test_show_lists_roles_only_in_visible_entities(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $person = Person::factory()->create();
        foreach ([$a, $b] as $e) {
            EntityOfficer::create(['entity_id' => $e->id, 'person_id' => $person->id, 'role' => 'director', 'effective_from' => '2024-01-01']);
        }
        $viewer = User::factory()->withRole(SystemRole::Hr)->create();
        $viewer->roleAssignments()->delete();
        $role = Role::create(['name' => 'pv', 'label' => 'PV']);
        $role->syncPermissions(['people.view']);
        $viewer->assignRole($role);
        $viewer->assignRole(SystemRole::Manager, $a);

        $this->actingAs($viewer->fresh())->get(route('persons.show', $person))
            ->assertInertia(fn ($page) => $page->has('roles', 1)->where('roles.0.entity.id', $a->id));
    }
}
