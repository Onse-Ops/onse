<?php

namespace Tests\Feature\Holding;

use App\Enums\OfficerRole;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\EntityOwnership;
use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfficerAndStructureTest extends TestCase
{
    use RefreshDatabase;

    public function test_officers_can_be_appointed_edited_and_removed(): void
    {
        $this->actingAs($this->owner());
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();

        $this->post(route('holding.entities.officers.store', $entity), [
            'person_id' => $person->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2024-01-01',
        ])->assertSessionHasNoErrors();

        $officer = $entity->officers()->sole();
        $this->assertSame(OfficerRole::Director, $officer->role);
        $this->assertTrue($officer->can_sign);

        $this->put(route('holding.entities.officers.update', [$entity, $officer]), [
            'person_id' => $person->id, 'role' => 'ceo', 'can_sign' => false, 'effective_from' => '2024-01-01', 'effective_to' => '2024-12-31',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($officer->fresh()->isActiveOn(now()));

        $this->delete(route('holding.entities.officers.destroy', [$entity, $officer]))->assertRedirect();
        $this->assertDatabaseCount('entity_officers', 0);
    }

    public function test_officer_validation(): void
    {
        $this->actingAs($this->owner());
        $entity = Entity::factory()->create();

        $this->post(route('holding.entities.officers.store', $entity), [
            'person_id' => Person::factory()->archived()->create()->id, 'role' => 'emperor', 'can_sign' => true, 'effective_from' => 'nope',
        ])->assertSessionHasErrors(['person_id', 'role', 'effective_from']);
    }

    public function test_structure_graph_follows_the_date_and_access(): void
    {
        $owner = $this->owner();
        [$hold, $sub, $other] = Entity::factory()->count(3)->create();
        $founder = Person::factory()->create(['legal_name' => 'Founder']);
        EntityOwnership::create(['entity_id' => $sub->id, 'owner_entity_id' => $hold->id, 'percentage' => 100, 'effective_from' => '2024-01-01']);
        EntityOwnership::create(['entity_id' => $hold->id, 'owner_person_id' => $founder->id, 'percentage' => 100, 'effective_from' => '2024-01-01']);

        $this->actingAs($owner)->get(route('holding.structure'))->assertInertia(fn ($page) => $page
            ->component('holding/structure')
            ->has('graph.nodes', 4) // 3 entities + founder
            ->has('graph.edges', 2));

        $this->actingAs($owner)->get(route('holding.structure', ['date' => '2023-06-01']))
            ->assertInertia(fn ($page) => $page->has('graph.edges', 0)->has('graph.nodes', 3));

        $this->actingAs($owner)->get(route('holding.structure', ['persons' => '0']))
            ->assertInertia(fn ($page) => $page->has('graph.nodes', 3)->has('graph.edges', 1));

        // Scoped viewer sees only their entity; edges from hidden entities are dropped.
        $this->actingAs($this->userWithRole(SystemRole::Manager, $sub))->get(route('holding.structure'))
            ->assertInertia(fn ($page) => $page->has('graph.nodes', 1)->has('graph.edges', 0));

        $this->actingAs($owner)->get(route('holding.structure', ['date' => 'garbage']))->assertOk();
        $this->assertNotNull($other);
    }

    public function test_structure_requires_entity_access(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Employee))->get(route('holding.structure'))->assertForbidden();
    }
}
