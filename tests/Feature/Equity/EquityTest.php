<?php

namespace Tests\Feature\Equity;

use App\Enums\SystemRole;
use App\Equity\Vesting;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOwnership;
use App\Models\EquityEvent;
use App\Models\EquityGrant;
use App\Models\EquityPlan;
use App\Models\Person;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EquityTest extends TestCase
{
    use RefreshDatabase;

    private Entity $entity;

    private Person $jane;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = Entity::factory()->create();
        $this->jane = Person::factory()->create();
        Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2024-01-01']);
        $this->actingAs($this->owner());
    }

    private function plan(int $pool = 100000): EquityPlan
    {
        $this->post(route('equity.plans.store'), ['entity_id' => $this->entity->id, 'name' => 'ESOP', 'pool_size' => $pool])->assertSessionHasNoErrors();

        return EquityPlan::query()->latest('id')->firstOrFail();
    }

    private function grant(EquityPlan $plan, array $overrides = []): EquityGrant
    {
        $this->post(route('equity.grants.store', $plan), array_merge([
            'person_id' => $this->jane->id, 'type' => 'options', 'quantity' => 4800, 'strike_price' => '0.10', 'strike_currency' => 'EUR',
            'grant_date' => '2025-01-01', 'vesting_start' => '2025-01-01', 'cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 1,
        ], $overrides))->assertSessionHasNoErrors();

        return EquityGrant::query()->latest('id')->firstOrFail();
    }

    public function test_vesting_with_cliff_and_frequency(): void
    {
        $g = $this->grant($this->plan());
        $v = app(Vesting::class);

        $this->assertSame(0, $v->vested($g, CarbonImmutable::parse('2025-12-31')));     // before cliff
        $this->assertSame(1200, $v->vested($g, CarbonImmutable::parse('2026-01-01')));  // cliff: 12/48
        $this->assertSame(1300, $v->vested($g, CarbonImmutable::parse('2026-02-15')));  // 13/48
        $this->assertSame(4800, $v->vested($g, CarbonImmutable::parse('2030-01-01')));  // capped

        $quarterly = $this->grant($this->plan(), ['frequency_months' => 3, 'quantity' => 1000, 'cliff_months' => 0, 'total_months' => 12]);
        $this->assertSame(0, $v->vested($quarterly, CarbonImmutable::parse('2025-03-31')));
        $this->assertSame(250, $v->vested($quarterly, CarbonImmutable::parse('2025-04-01')));
        $this->assertCount(4, $v->schedule($quarterly));
    }

    public function test_exercise_and_cancellation(): void
    {
        $g = $this->grant($this->plan());

        // Today is 2026-11-27: 22 months → 2200 vested.
        $this->post(route('equity.grants.exercise', $g), ['quantity' => 2201, 'date' => '2026-11-27'])->assertSessionHasErrors('quantity');
        $this->post(route('equity.grants.exercise', $g), ['quantity' => 1000, 'date' => '2026-11-27'])->assertSessionHasNoErrors();

        $this->post(route('equity.grants.cancel', $g), ['date' => '2026-11-27', 'notes' => 'Left'])->assertSessionHasNoErrors();
        $s = app(Vesting::class)->summary($g->fresh()->load('events'), CarbonImmutable::parse('2028-01-01'));
        $this->assertSame(2200, $s['vested']);
        $this->assertSame(2600, $s['forfeited']);
        $this->assertSame(1200, $s['exercisable']);

        $this->expectException(\LogicException::class);
        EquityEvent::query()->first()->delete();
    }

    public function test_pool_limits_and_cap_table(): void
    {
        $plan = $this->plan(5000);
        $this->grant($plan);
        $this->post(route('equity.grants.store', $plan), [
            'person_id' => $this->jane->id, 'type' => 'rsu', 'quantity' => 201, 'grant_date' => '2025-01-01', 'vesting_start' => '2025-01-01', 'cliff_months' => 0, 'total_months' => 12, 'frequency_months' => 1,
        ])->assertSessionHasErrors('quantity');

        $founder = Person::factory()->create(['legal_name' => 'Founder']);
        EntityOwnership::query()->create(['entity_id' => $this->entity->id, 'owner_person_id' => $founder->id, 'percentage' => '100', 'shares' => 95000, 'effective_from' => '2020-01-01']);

        $this->get(route('equity.index', ['entity' => $this->entity->id]))->assertInertia(fn ($p) => $p
            ->where('capTable.issued', 95000)
            ->where('capTable.holders.0.diluted', '95.00')
            ->where('capTable.poolDiluted', '5.00')
            ->where('plans.0.available', 200));
    }

    public function test_grants_only_for_connected_people_and_access(): void
    {
        $plan = $this->plan();
        $stranger = Person::factory()->create();
        $this->post(route('equity.grants.store', $plan), [
            'person_id' => $stranger->id, 'type' => 'options', 'quantity' => 1, 'grant_date' => '2025-01-01', 'vesting_start' => '2025-01-01', 'cliff_months' => 0, 'total_months' => 0, 'frequency_months' => 1,
        ])->assertSessionHasErrors('person_id');

        $grant = $this->grant($plan);
        $user = User::factory()->create();
        $this->jane->forceFill(['user_id' => $user->id])->save();
        $this->actingAs($user)->get(route('equity.grants.show', $grant))->assertOk()->assertInertia(fn ($p) => $p->where('canManage', false));
        $this->actingAs($user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('grants.0.id', $grant->id));
        $this->actingAs($user)->post(route('equity.grants.exercise', $grant), ['quantity' => 1, 'date' => '2026-11-27'])->assertForbidden();
        $this->actingAs($this->userWithRole(SystemRole::Manager, Entity::factory()->create()))->get(route('equity.grants.show', $grant))->assertForbidden();
    }
}
