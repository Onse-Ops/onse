<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\Role;
use App\Models\SsoGroupMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SsoGroupMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_mappings_can_be_added_and_removed(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create();

        $this->actingAs($owner)->post(route('admin.sso-mappings.store'), [
            'group' => '  onse-managers  ',
            'role_id' => Role::findByName(SystemRole::Manager)->id,
            'entity_id' => $entity->id,
        ])->assertSessionHasNoErrors();

        $mapping = SsoGroupMapping::query()->firstOrFail();
        $this->assertSame('onse-managers', $mapping->group);
        $this->assertSame($entity->id, $mapping->entity_id);

        $this->actingAs($owner)->get(route('admin.sso-mappings.index'))
            ->assertInertia(fn ($page) => $page->component('admin/sso-mappings/index')->has('mappings', 1));

        $this->actingAs($owner)->delete(route('admin.sso-mappings.destroy', $mapping))->assertRedirect();
        $this->assertDatabaseCount('sso_group_mappings', 0);
    }

    public function test_duplicates_are_rejected_case_insensitively(): void
    {
        $role = Role::findByName(SystemRole::Finance);
        SsoGroupMapping::create(['group' => 'Onse-Finance', 'role_id' => $role->id]);

        $this->actingAs($this->owner())->post(route('admin.sso-mappings.store'), [
            'group' => 'onse-finance', 'role_id' => $role->id,
        ])->assertSessionHasErrors('group');

        // Same group, same role, different scope is fine.
        $this->actingAs($this->owner())->post(route('admin.sso-mappings.store'), [
            'group' => 'onse-finance', 'role_id' => $role->id, 'entity_id' => Entity::factory()->create()->id,
        ])->assertSessionHasNoErrors();
    }

    public function test_owner_mapping_must_be_global(): void
    {
        $this->actingAs($this->owner())->post(route('admin.sso-mappings.store'), [
            'group' => 'owners',
            'role_id' => Role::findByName(SystemRole::Owner)->id,
            'entity_id' => Entity::factory()->create()->id,
        ])->assertSessionHasErrors('entity_id');
    }

    public function test_only_user_managers_can_edit_mappings(): void
    {
        $this->actingAs($this->userWithRole(SystemRole::Finance))->post(route('admin.sso-mappings.store'), [
            'group' => 'x', 'role_id' => Role::findByName(SystemRole::Owner)->id,
        ])->assertForbidden();
    }
}
