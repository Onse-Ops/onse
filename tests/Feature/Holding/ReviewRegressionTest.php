<?php

namespace Tests\Feature\Holding;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Regression tests from the Phase 1 code review.
 */
class ReviewRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function entityAdmin(Entity $entity): User
    {
        $role = Role::create(['name' => 'ea', 'label' => 'EA']);
        $role->syncPermissions(['entities.view', 'entities.manage']);

        return User::factory()->withRole($role, $entity)->create();
    }

    public function test_appointment_of_an_archived_person_can_still_be_ended(): void
    {
        $this->actingAs($this->owner());
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();
        $officer = EntityOfficer::create(['entity_id' => $entity->id, 'person_id' => $person->id, 'role' => 'director', 'effective_from' => '2024-01-01']);
        $person->forceFill(['archived_at' => now()])->save();

        $this->put(route('holding.entities.officers.update', [$entity, $officer]), [
            'person_id' => $person->id, 'role' => 'director', 'can_sign' => false, 'effective_from' => '2024-01-01', 'effective_to' => '2025-06-30',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2025-06-30', $officer->fresh()->effective_to->toDateString());

        // …but an archived person cannot be newly appointed.
        $this->post(route('holding.entities.officers.store', $entity), [
            'person_id' => $person->id, 'role' => 'ceo', 'can_sign' => false, 'effective_from' => '2025-01-01',
        ])->assertSessionHasErrors('person_id');
    }

    public function test_scoped_manager_can_end_a_holding_by_a_hidden_owner_and_never_sees_its_name(): void
    {
        [$secret, $sub] = Entity::factory()->count(2)->create();
        $secret->update(['name' => 'SecretCo', 'code' => 'SECRET']);
        $ownership = EntityOwnership::create(['entity_id' => $sub->id, 'owner_entity_id' => $secret->id, 'percentage' => 100, 'effective_from' => '2024-01-01']);
        EntityOwnership::create(['entity_id' => $secret->id, 'owner_person_id' => Person::factory()->create()->id, 'percentage' => 10, 'effective_from' => '2024-01-01']);
        $manager = $this->entityAdmin($sub);

        $page = $this->actingAs($manager)->get(route('holding.entities.show', $sub));
        $page->assertInertia(fn ($p) => $p->where('shareholders.0.owner.name', null)->where('shareholders.0.owner.visible', false));
        $this->assertStringNotContainsString('SecretCo', $page->getContent());
        $this->assertStringNotContainsString('SECRET', $page->getContent());

        $this->actingAs($manager)->put(route('holding.entities.ownerships.update', [$sub, $ownership]), [
            'owner_entity_id' => $secret->id, 'percentage' => 100, 'effective_from' => '2024-01-01', 'effective_to' => '2025-12-31',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2025-12-31', $ownership->fresh()->effective_to->toDateString());
    }

    public function test_subsidiary_counts_include_only_visible_entities(): void
    {
        [$parent, $visible, $hidden] = Entity::factory()->count(3)->create();
        foreach ([$visible, $hidden] as $child) {
            EntityOwnership::create(['entity_id' => $child->id, 'owner_entity_id' => $parent->id, 'percentage' => 100, 'effective_from' => '2024-01-01']);
        }
        $viewer = User::factory()->withRole(SystemRole::Auditor, $parent)->create();
        $viewer->assignRole(SystemRole::Auditor, $visible);

        $this->actingAs($viewer)->get(route('holding.entities.index'))
            ->assertInertia(fn ($p) => $p->where('entities', fn ($rows) => collect($rows)->firstWhere('id', $parent->id)['subsidiariesCount'] === 1));
    }

    public function test_changes_to_personal_identifiers_leave_a_redacted_audit_trail(): void
    {
        $this->actingAs($this->owner());
        $person = Person::factory()->create(['tax_id' => 'OLD-TAX']);

        $this->put(route('persons.update', $person), ['legal_name' => $person->legal_name, 'tax_id' => 'NEW-TAX'])->assertSessionHasNoErrors();

        $marker = Activity::query()->where('event', 'sensitive_updated')->sole();
        $this->assertSame(['tax_id'], $marker->properties['fields']);
        $this->assertStringNotContainsString('NEW-TAX', json_encode($marker->toArray()));

        // Saving the same values again is not a change.
        $this->put(route('persons.update', $person), ['legal_name' => $person->legal_name, 'tax_id' => 'NEW-TAX']);
        $this->assertSame(1, Activity::query()->where('event', 'sensitive_updated')->count());
    }

    public function test_search_treats_wildcards_literally(): void
    {
        $owner = $this->owner();
        Entity::factory()->create(['code' => 'A_B', 'name' => 'Underscore']);
        Entity::factory()->create(['code' => 'AXB', 'name' => 'Plain']);
        Person::factory()->create(['legal_name' => '100% Real']);
        Person::factory()->create(['legal_name' => 'Other']);

        $this->actingAs($owner)->get(route('holding.entities.index', ['search' => 'a_b']))->assertInertia(fn ($p) => $p->has('entities', 1)->where('entities.0.code', 'A_B'));
        $this->actingAs($owner)->get(route('holding.entities.index', ['search' => '%']))->assertInertia(fn ($p) => $p->has('entities', 0));
        $this->actingAs($owner)->getJson(route('persons.lookup', ['q' => '%']))->assertJsonCount(1)->assertJsonPath('0.name', '100% Real');
        $this->actingAs($owner)->get(route('admin.users.index', ['search' => '%']))->assertInertia(fn ($p) => $p->has('users.data', 0));
    }

    public function test_logo_changes_are_audited_and_confirmed(): void
    {
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        $this->actingAs($this->owner());
        $entity = Entity::factory()->create();

        $this->post(route('holding.entities.logo.update', $entity), ['logo' => UploadedFile::fake()->image('l.png')]);
        $this->delete(route('holding.entities.logo.destroy', $entity))->assertSessionHas('inertia.flash_data');

        $this->assertDatabaseHas('activity_log', ['event' => 'logo_updated', 'subject_id' => $entity->id]);
        $this->assertDatabaseHas('activity_log', ['event' => 'logo_removed', 'subject_id' => $entity->id]);
    }
}
