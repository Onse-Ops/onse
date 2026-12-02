<?php

namespace Tests\Feature\Holding;

use App\Actions\Holding\DeleteEntity;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\GlAccount;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Finance\LedgerTestCase;

class EntityArchiveAndDeleteTest extends LedgerTestCase
{
    public function test_inactive_entities_leave_the_switcher_and_new_forms_but_not_existing_records(): void
    {
        $hold = $this->entity();
        $old = $this->entity('OLD');
        $card = $this->moneyAccount($old, 'EUR', name: 'Old card');
        $old->update(['status' => 'dormant']);
        $owner = $this->owner();
        $this->actingAs($owner);

        $codes = fn (string $key) => fn ($p) => $p->where($key, fn ($list) => collect($list)->pluck('code')->all() === ['HOLD']);
        $this->get(route('dashboard'))->assertInertia($codes('entitySwitcher.entities'));
        $this->get(route('finance.transactions.create', 'expense'))->assertInertia($codes('entities'));
        $this->get(route('finance.money-accounts.create'))->assertInertia($codes('entities'));

        // The account it already has still opens with its entity.
        $this->get(route('finance.money-accounts.edit', $card))
            ->assertInertia(fn ($p) => $p->where('entities', fn ($list) => collect($list)->pluck('code')->sort()->values()->all() === ['HOLD', 'OLD']));

        // Picked in the switcher before it went dormant: it stays there until changed.
        $old->update(['status' => 'active']);
        $this->put(route('current-entity.update'), ['entity_id' => $old->id]);
        $old->update(['status' => 'liquidated']);
        $this->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('entitySwitcher.current', $old->id)->has('entitySwitcher.entities', 2));

        // Lists and reports still show it.
        $this->get(route('holding.entities.index'))->assertInertia(fn ($p) => $p->has('entities', 2));
        $this->assertNotNull($hold->fresh());
    }

    public function test_only_an_empty_entity_can_be_deleted(): void
    {
        $empty = $this->entity('OOPS');
        $used = $this->entity('USED');
        $this->moneyAccount($used, 'EUR');
        $this->assertGreaterThan(0, GlAccount::query()->where('entity_id', $empty->id)->count());
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('holding.entities.edit', $empty))->assertInertia(fn ($p) => $p->where('deletable', true));
        $this->actingAs($owner)->get(route('holding.entities.edit', $used))->assertInertia(fn ($p) => $p->where('deletable', false));

        // Entity-scoped managers can't, even for an empty one.
        $this->actingAs($this->userWithRole(SystemRole::Finance))->delete(route('holding.entities.destroy', $empty))->assertForbidden();

        $this->actingAs($owner)->delete(route('holding.entities.destroy', $used))->assertSessionHasErrors('entity');
        $this->assertNotNull($used->fresh());

        $this->actingAs($owner)->delete(route('holding.entities.destroy', $empty))->assertSessionHasNoErrors()->assertRedirect(route('holding.entities.index'));
        $this->assertNull(Entity::query()->find($empty->id));
        $this->assertSame(0, GlAccount::query()->where('entity_id', $empty->id)->count());
        $this->assertDatabaseHas('activity_log', ['subject_type' => (new Entity)->getMorphClass(), 'subject_id' => $empty->id, 'event' => 'deleted']);
    }

    public function test_every_reference_to_entities_is_classified(): void
    {
        $known = collect(DeleteEntity::SETUP)->map(fn ($column, $table) => "{$table}.{$column}")->values()
            ->merge(collect(DeleteEntity::BLOCKING)->map(fn ($pair) => implode('.', $pair)));

        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $fk) {
                if ($fk['foreign_table'] === 'entities') {
                    $ref = $table['name'].'.'.implode(',', $fk['columns']);
                    $this->assertContains($ref, $known, "{$ref} references entities: add it to DeleteEntity::SETUP or ::BLOCKING.");
                }
            }
        }
    }
}
