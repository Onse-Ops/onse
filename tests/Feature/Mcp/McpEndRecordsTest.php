<?php

namespace Tests\Feature\Mcp;

use App\Actions\Holding\SaveOwnership;
use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\EndRecordsTool;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

class McpEndRecordsTest extends LedgerTestCase
{
    /** @param list<array<string, mixed>> $items */
    private function end(User $user, array $items): TestResponse
    {
        return OnseServer::actingAs($user)->tool(EndRecordsTool::class, ['items' => $items]);
    }

    public function test_ends_an_engagement_and_its_pay(): void
    {
        $a = $this->entity('ALPHA');
        $jane = Person::factory()->create(['legal_name' => 'Jane Doe', 'email' => 'jane@example.com']);
        $job = Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $pay = $job->compensations()->create(['amount' => '5000', 'currency_code' => 'EUR', 'period' => 'monthly', 'effective_from' => '2026-01-01']);
        $owner = $this->owner();

        $this->end($owner, [
            ['kind' => 'engagement', 'entity' => 'ALPHA', 'person' => 'jane@example.com', 'end_date' => '2026-10-31'],
            ['kind' => 'pay', 'id' => $pay->id, 'end_date' => '2026-10-31'],
        ])->assertSee('"ok":2');

        $job->refresh();
        $this->assertSame('2026-10-31', $job->end_date?->toDateString());
        $this->assertSame('ended', $job->status->value); // the last day has passed
        $this->assertSame('2026-10-31', $pay->fresh()?->effective_to?->toDateString());
        $this->assertSame(1, Engagement::query()->count());
        $this->assertSame(1, Compensation::query()->count());
    }

    public function test_a_future_last_day_keeps_the_engagement_running(): void
    {
        $a = $this->entity('ALPHA');
        $jane = Person::factory()->create(['email' => 'jane@example.com']);
        $job = Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);

        $this->end($this->owner(), [['kind' => 'engagement', 'id' => $job->id, 'end_date' => now()->addMonth()->toDateString()]])->assertSee('"status":"active"');
        // Not before it started.
        $this->end($this->owner(), [['kind' => 'engagement', 'id' => $job->id, 'end_date' => '2025-12-31']])->assertSee('"failed":1')->assertSee('end_date');
    }

    public function test_pay_rules_still_apply(): void
    {
        $a = $this->entity('ALPHA');
        $jane = Person::factory()->create(['email' => 'jane@example.com']);
        $job = Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $old = $job->compensations()->create(['amount' => '4000', 'currency_code' => 'EUR', 'period' => 'monthly', 'effective_from' => '2026-01-01', 'effective_to' => '2026-05-31']);
        $job->compensations()->create(['amount' => '5000', 'currency_code' => 'EUR', 'period' => 'monthly', 'effective_from' => '2026-06-01']);

        // Moving the old record's end into the next one would overlap.
        $this->end($this->owner(), [['kind' => 'pay', 'id' => $old->id, 'end_date' => '2026-07-31']])->assertSee('overlaps');
        $this->assertSame('2026-05-31', $old->fresh()?->effective_to?->toDateString());
        // Without an id, the open record is the one ended.
        $this->end($this->owner(), [['kind' => 'pay', 'entity' => 'ALPHA', 'person' => 'jane@example.com', 'end_date' => '2026-11-30']])->assertSee('"ok":1');
        $this->assertSame(0, $job->compensations()->getQuery()->whereNull('effective_to')->count());
    }

    public function test_ends_shareholdings_and_officer_roles(): void
    {
        $hold = $this->entity('HOLD');
        $ops = $this->entity('OPS');
        $jane = Person::factory()->create(['legal_name' => 'Jane Doe', 'email' => 'jane@example.com']);
        $stake = app(SaveOwnership::class)->handle($ops, ['owner_entity_id' => $hold->id, 'percentage' => '60', 'effective_from' => '2026-01-01']);
        $personal = app(SaveOwnership::class)->handle($ops, ['owner_person_id' => $jane->id, 'percentage' => '40', 'effective_from' => '2026-01-01']);
        $director = $ops->officers()->create(['person_id' => $jane->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01']);

        $this->end($this->owner(), [
            ['kind' => 'shareholding', 'id' => $stake->id, 'end_date' => '2026-09-30'],
            ['kind' => 'shareholding', 'entity' => 'OPS', 'owner_person' => 'jane@example.com', 'end_date' => '2026-09-30'],
            ['kind' => 'officer', 'entity' => 'OPS', 'person' => 'Jane Doe', 'role' => 'director', 'end_date' => '2026-09-30'],
            ['kind' => 'officer', 'id' => $director->id, 'end_date' => '2025-01-01'], // before the appointment
        ])->assertSee('"ok":3')->assertSee('"failed":1');

        $this->assertSame('2026-09-30', $stake->fresh()?->effective_to?->toDateString());
        $this->assertSame('2026-09-30', $personal->fresh()?->effective_to?->toDateString());
        $this->assertSame('2026-09-30', $director->fresh()?->effective_to?->toDateString());
        $this->assertSame(2, EntityOwnership::query()->count());
        $this->assertSame(1, EntityOfficer::query()->count());
    }

    public function test_needs_the_same_permissions_as_the_app(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $jane = Person::factory()->create(['email' => 'jane@example.com']);
        $job = Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $pay = $job->compensations()->create(['amount' => '5000', 'currency_code' => 'EUR', 'period' => 'monthly', 'effective_from' => '2026-01-01']);
        $stake = app(SaveOwnership::class)->handle($a, ['owner_entity_id' => $b->id, 'percentage' => '60', 'effective_from' => '2026-01-01']);
        $director = $a->officers()->create(['person_id' => $jane->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01']);

        // HR of another entity: nothing of ALPHA.
        $this->end($this->userWithRole(SystemRole::Hr, $b), [['kind' => 'engagement', 'id' => $job->id, 'end_date' => '2026-10-31']])->assertSee('You do not have access');
        // HR of ALPHA manages people but not pay, shareholdings or officers.
        $hr = $this->userWithRole(SystemRole::Hr, $a);
        $this->end($hr, [
            ['kind' => 'pay', 'id' => $pay->id, 'end_date' => '2026-10-31'],
            ['kind' => 'shareholding', 'id' => $stake->id, 'end_date' => '2026-10-31'],
            ['kind' => 'officer', 'id' => $director->id, 'end_date' => '2026-10-31'],
        ])->assertSee('"failed":3');
        $this->end($hr, [['kind' => 'engagement', 'id' => $job->id, 'end_date' => '2026-10-31']])->assertSee('"ok":1');

        // entities.manage of the owning entity is not enough for the owned one.
        $role = Role::query()->create(['name' => 'em', 'label' => 'EM', 'is_system' => false]);
        $role->syncPermissions(['entities.view', 'entities.manage']);
        $this->end($this->userWithRole('em', $b), [['kind' => 'shareholding', 'id' => $stake->id, 'end_date' => '2026-10-31']])->assertSee('You do not have access');
        $this->assertNull($stake->fresh()?->effective_to);
        $this->assertNull($pay->fresh()?->effective_to);
        $this->assertNull($director->fresh()?->effective_to);
    }

    public function test_a_missing_person_never_matches_a_blank_preferred_name(): void
    {
        $a = $this->entity('ALPHA');
        $jane = Person::factory()->create(['legal_name' => 'Jane Doe', 'preferred_name' => '', 'email' => 'jane@example.com']);
        $job = Engagement::query()->create(['person_id' => $jane->id, 'entity_id' => $a->id, 'type' => 'employment', 'title' => 'CTO', 'start_date' => '2026-01-01']);
        $pay = $job->compensations()->create(['amount' => '5000', 'currency_code' => 'EUR', 'period' => 'monthly', 'effective_from' => '2026-01-01']);
        $director = $a->officers()->create(['person_id' => $jane->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01']);

        $this->end($this->owner(), [
            ['kind' => 'engagement', 'entity' => 'ALPHA', 'end_date' => '2026-10-31'],
            ['kind' => 'pay', 'entity' => 'ALPHA', 'person' => '', 'end_date' => '2026-10-31'],
            ['kind' => 'officer', 'entity' => 'ALPHA', 'end_date' => '2026-10-31'],
        ])->assertSee('"failed":3')->assertSee('Name the person');

        $this->assertNull($job->fresh()?->end_date);
        $this->assertNull($pay->fresh()?->effective_to);
        $this->assertNull($director->fresh()?->effective_to);
    }

    public function test_reopening_a_director_with_a_login_needs_the_compliance_right(): void
    {
        $a = $this->entity('ALPHA');
        $login = User::factory()->create();
        $jane = Person::factory()->create(['user_id' => $login->id]);
        $director = $a->officers()->create(['person_id' => $jane->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2025-01-01', 'effective_to' => '2025-12-31']);
        $with = function (string ...$permissions): User {
            $role = Role::create(['name' => 'r'.count($permissions), 'label' => 'R']);
            $role->syncPermissions(array_values($permissions));

            return User::factory()->withRole($role)->create();
        };
        $manager = $with('entities.view', 'entities.manage', 'people.view');
        $until = fn (string $date) => [['kind' => 'officer', 'id' => $director->id, 'end_date' => $date]];

        $this->end($manager, $until('2099-12-31'))->assertSee('"failed":1')->assertSee('compliance files');
        $this->assertSame('2025-12-31', $director->fresh()?->effective_to?->toDateString());
        $this->assertFalse($login->fresh()->can('compliance.view', $a));
        // A correction that leaves it over is no grant; ending sooner neither.
        $this->end($manager, $until('2026-03-31'))->assertSee('"ok":1');
        $this->end($manager, $until('2025-06-30'))->assertSee('"ok":1');

        $this->end($with('entities.view', 'entities.manage', 'people.view', 'compliance.view', 'compliance.manage'), $until('2099-12-31'))->assertSee('"ok":1');
        $this->assertTrue($login->fresh()->can('compliance.view', $a));
    }
}
