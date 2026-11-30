<?php

namespace Tests\Feature\Holding;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\EntityGroup;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\RoleAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupsAndSwitcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_groups_crud_requires_global_entity_management(): void
    {
        $entity = Entity::factory()->create();
        $this->actingAs($this->userWithRole(SystemRole::Manager, $entity))->get(route('holding.groups.index'))->assertForbidden();

        $this->actingAs($this->owner());
        $this->post(route('holding.groups.store'), ['name' => ' EU ', 'color' => 'blue'])->assertSessionHasNoErrors();
        $group = EntityGroup::query()->sole();
        $this->assertSame('EU', $group->name);

        $this->post(route('holding.groups.store'), ['name' => 'EU', 'color' => 'blue'])->assertSessionHasErrors('name');
        $this->post(route('holding.groups.store'), ['name' => 'X', 'color' => 'neon'])->assertSessionHasErrors('color');

        $this->put(route('holding.groups.update', $group), ['name' => 'Europe', 'color' => 'green'])->assertSessionHasNoErrors();
        $group->entities()->attach($entity);
        $this->delete(route('holding.groups.destroy', $group));
        $this->assertDatabaseCount('entity_groups', 0);
        $this->assertNotNull($entity->fresh());
    }

    public function test_switcher_lists_accessible_entities_and_persists_choice(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('entitySwitcher.current', null)
            ->has('entitySwitcher.entities', 2));

        $this->actingAs($owner)->put(route('current-entity.update'), ['entity_id' => $b->id])->assertRedirect();
        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('entitySwitcher.current', $b->id));

        $this->actingAs($owner)->put(route('current-entity.update'), ['entity_id' => null]);
        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(fn ($page) => $page->where('entitySwitcher.current', null));
        $this->assertNotNull($a);
    }

    public function test_switcher_rejects_inaccessible_entities_and_forgets_revoked_ones(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $manager = $this->userWithRole(SystemRole::Manager, $a);

        $this->actingAs($manager)->put(route('current-entity.update'), ['entity_id' => $b->id])->assertForbidden();

        $this->actingAs($manager)->put(route('current-entity.update'), ['entity_id' => $a->id]);
        RoleAssignment::query()->where('user_id', $manager->id)->update(['entity_id' => $b->id]);

        $this->actingAs($manager->fresh())->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('entitySwitcher.current', null));
    }

    public function test_switcher_is_hidden_without_entity_access(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Employee))->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->where('entitySwitcher', null));
    }

    public function test_current_entity_filters_the_directory(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $inA = Person::factory()->create();
        Person::factory()->create();
        EntityOfficer::create(['entity_id' => $a->id, 'person_id' => $inA->id, 'role' => 'director', 'effective_from' => '2024-01-01']);
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('persons.index'))->assertInertia(fn ($page) => $page->has('persons.data', 2));

        $this->actingAs($owner)->put(route('current-entity.update'), ['entity_id' => $a->id]);
        $this->actingAs($owner)->get(route('persons.index'))->assertInertia(fn ($page) => $page
            ->has('persons.data', 1)
            ->where('persons.data.0.id', $inA->id)
            ->where('currentEntity.id', $a->id));
        $this->assertNotNull($b);
    }
}
