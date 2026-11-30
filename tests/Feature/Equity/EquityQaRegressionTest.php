<?php

namespace Tests\Feature\Equity;

use App\Actions\Holding\SaveOwnership;
use App\Equity\Vesting;
use App\Ledger\LedgerException;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOwnership;
use App\Models\EquityGrant;
use App\Models\EquityPlan;
use App\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Regressions from the equity / shareholding QA pass. */
class EquityQaRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Entity $entity;

    private Person $jane;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 12:00'));
        $this->entity = Entity::factory()->create(['code' => 'OPCO']);
        $this->jane = Person::factory()->create();
        Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2024-01-01']);
        $this->actingAs($this->owner());
    }

    private function grant(int $pool = 100000): EquityGrant
    {
        $this->post(route('equity.plans.store'), ['entity_id' => $this->entity->id, 'name' => 'ESOP', 'pool_size' => $pool])->assertSessionHasNoErrors();
        $plan = EquityPlan::query()->latest('id')->firstOrFail();
        $this->post(route('equity.grants.store', $plan), [
            'person_id' => $this->jane->id, 'type' => 'options', 'quantity' => 48000, 'strike_price' => '0.10', 'strike_currency' => 'EUR',
            'grant_date' => '2025-01-31', 'vesting_start' => '2025-01-31', 'cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 1,
        ])->assertSessionHasNoErrors();

        return EquityGrant::query()->latest('id')->firstOrFail();
    }

    public function test_a_cancellation_date_in_the_future_is_refused(): void
    {
        $g = $this->grant();
        $this->post(route('equity.grants.cancel', $g), ['date' => '2026-11-28'])->assertSessionHasErrors('date');
        $this->assertNull($g->fresh()?->cancelled_on);

        try {
            app(Vesting::class)->cancel($g, CarbonImmutable::parse('2027-01-01'), null, null);
            $this->fail('A future cancellation must be refused.');
        } catch (LedgerException $e) {
            $this->assertSame('date', $e->field);
        }

        // Today is fine, and the list agrees with the summary.
        $this->post(route('equity.grants.cancel', $g), ['date' => '2026-11-27'])->assertSessionHasNoErrors();
        $grant = $this->get(route('equity.index', ['entity' => $this->entity->id]))->assertOk()->inertiaProps('plans.0.grants.0');
        $this->assertTrue($grant['cancelled']);
        $this->assertSame(48000 - 21000, $grant['forfeited']); // 21 months vested by 2026-11-27
    }

    public function test_the_pool_cannot_shrink_below_what_is_granted(): void
    {
        $plan = $this->grant()->plan;
        $this->put(route('equity.plans.update', $plan), ['entity_id' => $this->entity->id, 'name' => 'ESOP', 'pool_size' => 47999])->assertSessionHasErrors('pool_size');
        $this->put(route('equity.plans.update', $plan), ['entity_id' => $this->entity->id, 'name' => 'ESOP 2', 'pool_size' => 48000])->assertSessionHasNoErrors();
        $plan->refresh();
        $this->assertSame(48000, $plan->pool_size);
        $this->assertSame('ESOP 2', $plan->name);
    }

    /** @return array<string, array{0: int|float|string, 1: string, 2: int}> */
    public static function percentages(): array
    {
        return [
            'whole' => ['60', '60.0000', 600000],
            'int' => [25, '25.0000', 250000],
            'four decimals' => ['33.3333', '33.3333', 333333],
            'one decimal' => ['12.5', '12.5000', 125000],
            'tiny' => ['0.0001', '0.0001', 1],
            'hundred' => ['100', '100.0000', 1000000],
            'beyond four places rounds half up' => ['10.00005', '10.0001', 100001],
        ];
    }

    #[DataProvider('percentages')]
    public function test_percentages_are_parsed_exactly(int|float|string $input, string $stored, int $units): void
    {
        $owner = Entity::factory()->create();
        $o = app(SaveOwnership::class)->handle($this->entity, ['owner_entity_id' => $owner->id, 'percentage' => $input, 'effective_from' => '2025-01-01']);

        $fresh = EntityOwnership::query()->findOrFail($o->id);
        $this->assertSame($units, $fresh->units());
        $this->assertSame($stored, $fresh->percentage);
    }

    /** @return array<string, array{0: string}> */
    public static function invalidPercentages(): array
    {
        return ['negative fraction' => ['-0.5'], 'zero' => ['0'], 'over' => ['100.0001'], 'text' => ['abc'], 'rounds to zero' => ['0.00004']];
    }

    #[DataProvider('invalidPercentages')]
    public function test_invalid_percentages_are_refused(string $input): void
    {
        $owner = Entity::factory()->create();
        $this->expectException(ValidationException::class);
        app(SaveOwnership::class)->handle($this->entity, ['owner_entity_id' => $owner->id, 'percentage' => $input, 'effective_from' => '2025-01-01']);
    }

    public function test_the_over_100_message_shows_the_exact_total(): void
    {
        $a = Entity::factory()->create();
        $b = Entity::factory()->create();
        app(SaveOwnership::class)->handle($this->entity, ['owner_entity_id' => $a->id, 'percentage' => '60.5', 'effective_from' => '2025-01-01']);

        try {
            app(SaveOwnership::class)->handle($this->entity, ['owner_entity_id' => $b->id, 'percentage' => '39.5001', 'effective_from' => '2025-01-01']);
            $this->fail('Over 100% must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('100.0001%', $e->errors()['percentage'][0]);
        }
    }
}
