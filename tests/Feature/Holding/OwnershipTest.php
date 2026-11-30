<?php

namespace Tests\Feature\Holding;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\EntityOwnership;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class OwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function add(Entity $entity, array $data): TestResponse
    {
        return $this->post(route('holding.entities.ownerships.store', $entity), array_merge([
            'percentage' => '50', 'effective_from' => '2024-01-01',
        ], $data));
    }

    public function test_person_and_entity_shareholders_can_be_added(): void
    {
        $this->actingAs($this->owner());
        [$hold, $sub] = Entity::factory()->count(2)->create();
        $person = Person::factory()->create();

        $this->add($sub, ['owner_entity_id' => $hold->id, 'percentage' => '66.6667', 'share_class' => 'A'])->assertSessionHasNoErrors();
        $this->add($sub, ['owner_person_id' => $person->id, 'percentage' => '33.3333'])->assertSessionHasNoErrors();

        $this->assertSame(['33.3333', '66.6667'], $sub->shareholders()->orderBy('percentage')->pluck('percentage')->map(fn ($p) => (string) $p)->all());
        $this->assertDatabaseHas('activity_log', ['subject_type' => (new EntityOwnership)->getMorphClass(), 'event' => 'created']);
    }

    public function test_exactly_one_owner_is_required(): void
    {
        $this->actingAs($this->owner());
        [$hold, $sub] = Entity::factory()->count(2)->create();

        $this->add($sub, [])->assertSessionHasErrors('owner');
        $this->add($sub, ['owner_entity_id' => $hold->id, 'owner_person_id' => Person::factory()->create()->id])->assertSessionHasErrors('owner');
    }

    public function test_an_entity_cannot_own_itself_or_create_a_cycle(): void
    {
        $this->actingAs($this->owner());
        [$a, $b, $c] = Entity::factory()->count(3)->create();

        $this->add($a, ['owner_entity_id' => $a->id])->assertSessionHasErrors('owner_entity_id');

        $this->add($b, ['owner_entity_id' => $a->id])->assertSessionHasNoErrors(); // A owns B
        $this->add($c, ['owner_entity_id' => $b->id])->assertSessionHasNoErrors(); // B owns C
        $this->add($a, ['owner_entity_id' => $c->id])->assertSessionHasErrors('owner_entity_id'); // C owns A → loop
    }

    public function test_shares_cannot_exceed_100_percent_on_any_day(): void
    {
        $this->actingAs($this->owner());
        $entity = Entity::factory()->create();
        [$p1, $p2, $p3] = Person::factory()->count(3)->create();

        $this->add($entity, ['owner_person_id' => $p1->id, 'percentage' => '60', 'effective_from' => '2024-01-01', 'effective_to' => '2024-06-30']);
        $this->add($entity, ['owner_person_id' => $p2->id, 'percentage' => '40', 'effective_from' => '2024-01-01'])->assertSessionHasNoErrors();

        // Overlaps the 60% period → 110% on 2024-03-01.
        $this->add($entity, ['owner_person_id' => $p3->id, 'percentage' => '10', 'effective_from' => '2024-03-01'])->assertSessionHasErrors('percentage');
        // A later period that starts after the 60% ended is fine: 40 + 60 = 100.
        $this->add($entity, ['owner_person_id' => $p3->id, 'percentage' => '60', 'effective_from' => '2024-07-01'])->assertSessionHasNoErrors();
        // A period that starts before and spans a later checkpoint is caught there.
        $this->add($entity, ['owner_person_id' => $p1->id, 'percentage' => '1', 'effective_from' => '2023-01-01'])->assertSessionHasErrors('percentage');
    }

    public function test_editing_a_holding_does_not_count_itself_twice(): void
    {
        $this->actingAs($this->owner());
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();
        $this->add($entity, ['owner_person_id' => $person->id, 'percentage' => '100']);
        $ownership = $entity->shareholders()->sole();

        $this->put(route('holding.entities.ownerships.update', [$entity, $ownership]), [
            'owner_person_id' => $person->id, 'percentage' => '100', 'effective_from' => '2024-01-01', 'effective_to' => '2025-01-31',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2025-01-31', $ownership->fresh()->effective_to->toDateString());
    }

    public function test_validation_of_numbers_and_dates(): void
    {
        $this->actingAs($this->owner());
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();

        $this->add($entity, ['owner_person_id' => $person->id, 'percentage' => '0'])->assertSessionHasErrors('percentage');
        $this->add($entity, ['owner_person_id' => $person->id, 'percentage' => '100.5'])->assertSessionHasErrors('percentage');
        $this->add($entity, ['owner_person_id' => $person->id, 'percentage' => '1.12345'])->assertSessionHasErrors('percentage');
        $this->add($entity, ['owner_person_id' => $person->id, 'effective_from' => '2024-05-01', 'effective_to' => '2024-04-01'])->assertSessionHasErrors('effective_to');
    }

    public function test_ownership_routes_check_entity_and_permission(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $person = Person::factory()->create();
        $foreign = EntityOwnership::create(['entity_id' => $b->id, 'owner_person_id' => $person->id, 'percentage' => 10, 'effective_from' => '2024-01-01']);

        // Another entity's row through this entity's URL.
        $this->actingAs($this->owner())->delete(route('holding.entities.ownerships.destroy', [$a, $foreign]))->assertNotFound();

        // Viewers cannot edit.
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->post(route('holding.entities.ownerships.store', $a), [
            'owner_person_id' => $person->id, 'percentage' => 10, 'effective_from' => '2024-01-01',
        ])->assertForbidden();
    }

    public function test_an_entity_owner_must_be_visible_to_the_editor(): void
    {
        [$a, $hidden] = Entity::factory()->count(2)->create();
        $role = Role::create(['name' => 'ea', 'label' => 'EA']);
        $role->syncPermissions(['entities.view', 'entities.manage']);
        $user = User::factory()->withRole($role, $a)->create();

        $this->actingAs($user)->post(route('holding.entities.ownerships.store', $a), [
            'owner_entity_id' => $hidden->id, 'percentage' => 10, 'effective_from' => '2024-01-01',
        ])->assertSessionHasErrors('owner_entity_id');
    }

    public function test_units_are_exact(): void
    {
        $this->assertSame(333333, EntityOwnership::toUnits('33.3333'));
        $this->assertSame(1_000_000, EntityOwnership::toUnits('100.0000'));
        $this->assertSame(5000, EntityOwnership::toUnits('0.5'));
    }
}
