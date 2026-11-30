<?php

namespace Tests\Feature\Holding;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\EntityGroup;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EntityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'hold-1', 'name' => 'Holding', 'legal_name' => 'Holding Ltd', 'legal_form' => 'Ltd',
            'country' => 'cy', 'functional_currency' => 'eur', 'status' => 'active',
            'registration_number' => 'HE 1', 'tax_id' => 'T1', 'vat_id' => 'CY1', 'address' => "1 Street\nLimassol",
            'incorporation_date' => '2021-03-15', 'fiscal_year_start_month' => 4,
            'website' => 'https://example.com', 'email' => 'office@example.com', 'notes' => 'n',
        ], $overrides);
    }

    private function entityAdmin(Entity $entity): User
    {
        $role = Role::create(['name' => 'entity-admin', 'label' => 'Entity admin']);
        $role->syncPermissions(['entities.view', 'entities.manage']);

        return User::factory()->withRole($role, $entity)->create();
    }

    public function test_owner_creates_an_entity_with_full_details(): void
    {
        $group = EntityGroup::create(['name' => 'EU', 'color' => 'blue']);

        $this->actingAs($this->owner())->post(route('holding.entities.store'), $this->payload(['groups' => [$group->id]]))
            ->assertSessionHasNoErrors()->assertRedirect();

        $entity = Entity::query()->where('code', 'HOLD-1')->sole();
        $this->assertSame('CY', $entity->country);
        $this->assertSame('EUR', $entity->functional_currency);
        $this->assertSame(4, $entity->fiscal_year_start_month);
        $this->assertSame('2021-03-15', $entity->incorporation_date->toDateString());
        $this->assertSame([$group->id], $entity->groups()->pluck('entity_groups.id')->all());
    }

    public function test_entity_validation(): void
    {
        Entity::factory()->create(['code' => 'TAKEN']);

        $this->actingAs($this->owner())->post(route('holding.entities.store'), $this->payload([
            'code' => 'taken', 'name' => '', 'country' => 'XX', 'functional_currency' => 'ABC', 'status' => 'gone',
            'fiscal_year_start_month' => 13, 'website' => 'javascript:alert(1)', 'incorporation_date' => now()->addDay()->toDateString(),
        ]))->assertSessionHasErrors(['code', 'name', 'country', 'functional_currency', 'status', 'fiscal_year_start_month', 'website', 'incorporation_date']);
    }

    public function test_show_page_presents_structure(): void
    {
        $entity = Entity::factory()->create();

        $this->actingAs($this->owner())->get(route('holding.entities.show', $entity))
            ->assertInertia(fn ($page) => $page->component('holding/entities/show')
                ->where('entity.code', $entity->code)
                ->where('canManage', true)
                ->has('shareholders', 0)
                ->has('officers', 0));
    }

    public function test_scoped_users_see_only_their_entities(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $manager = $this->userWithRole(SystemRole::Manager, $a);

        $this->actingAs($manager)->get(route('holding.entities.index'))
            ->assertInertia(fn ($page) => $page->has('entities', 1)->where('entities.0.id', $a->id)->where('canCreate', false));
        $this->actingAs($manager)->get(route('holding.entities.show', $a))->assertOk()
            ->assertInertia(fn ($page) => $page->where('canManage', false));
        $this->actingAs($manager)->get(route('holding.entities.show', $b))->assertForbidden();
    }

    public function test_manage_permission_is_scoped_and_groups_need_global(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $group = EntityGroup::create(['name' => 'X', 'color' => 'red']);
        $user = $this->entityAdmin($a);

        $this->actingAs($user)->put(route('holding.entities.update', $a), $this->payload(['code' => $a->code, 'name' => 'Renamed', 'groups' => [$group->id]]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $a->fresh()->name);
        $this->assertSame(0, $a->groups()->count(), 'entity-scoped admins cannot change holding-wide groups');

        $this->actingAs($user)->put(route('holding.entities.update', $b), $this->payload(['code' => $b->code]))->assertForbidden();
        $this->actingAs($user)->get(route('holding.entities.create'))->assertForbidden();
    }

    public function test_index_filters_by_search_status_and_group(): void
    {
        $owner = $this->owner();
        $eu = EntityGroup::create(['name' => 'EU', 'color' => 'blue']);
        $a = Entity::factory()->create(['code' => 'ALPHA', 'name' => 'Alpha']);
        Entity::factory()->create(['code' => 'BETA', 'name' => 'Beta', 'status' => 'dormant']);
        $eu->entities()->attach($a);

        $this->actingAs($owner)->get(route('holding.entities.index', ['search' => 'alp']))->assertInertia(fn ($p) => $p->has('entities', 1));
        $this->actingAs($owner)->get(route('holding.entities.index', ['status' => 'dormant']))->assertInertia(fn ($p) => $p->has('entities', 1)->where('entities.0.code', 'BETA'));
        $this->actingAs($owner)->get(route('holding.entities.index', ['group' => $eu->id]))->assertInertia(fn ($p) => $p->has('entities', 1)->where('entities.0.code', 'ALPHA'));
    }

    public function test_logo_upload_serve_and_remove(): void
    {
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        $owner = $this->owner();
        $entity = Entity::factory()->create();

        $this->actingAs($owner)->post(route('holding.entities.logo.update', $entity), [
            'logo' => UploadedFile::fake()->image('logo.png', 200, 200),
        ])->assertSessionHasNoErrors();

        $path = $entity->fresh()->logo_path;
        Storage::disk('local')->assertExists($path);
        $this->actingAs($owner)->get(route('holding.entities.logo', $entity))->assertOk();

        // Replacing deletes the old file.
        $this->actingAs($owner)->post(route('holding.entities.logo.update', $entity), ['logo' => UploadedFile::fake()->image('new.png')]);
        Storage::disk('local')->assertMissing($path);

        $this->actingAs($owner)->delete(route('holding.entities.logo.destroy', $entity));
        $this->assertNull($entity->fresh()->logo_path);
        $this->actingAs($owner)->get(route('holding.entities.logo', $entity))->assertNotFound();
    }

    public function test_logo_rules_and_access(): void
    {
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        [$a, $b] = Entity::factory()->count(2)->create();

        $this->actingAs($this->owner())->post(route('holding.entities.logo.update', $a), [
            'logo' => UploadedFile::fake()->create('evil.svg', 10, 'image/svg+xml'),
        ])->assertSessionHasErrors('logo');

        $this->actingAs($this->owner())->post(route('holding.entities.logo.update', $b), ['logo' => UploadedFile::fake()->image('l.png')]);
        $this->actingAs($this->userWithRole(SystemRole::Manager, $a))->get(route('holding.entities.logo', $b))->assertForbidden();
    }
}
