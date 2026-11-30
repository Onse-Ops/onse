<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class EngagementTest extends TestCase
{
    use RefreshDatabase;

    private function engagementPayload(Entity $entity, array $overrides = []): array
    {
        return array_merge([
            'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01',
            'status' => 'active', 'fte' => '1',
        ], $overrides);
    }

    public function test_hr_adds_engagements_and_pay(): void
    {
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();
        $this->actingAs($this->owner());

        $this->post(route('engagements.store', $person), $this->engagementPayload($entity, ['probation_end' => '2026-04-01']))->assertSessionHasNoErrors();
        $engagement = $person->engagements()->sole();

        $this->post(route('compensations.store', $engagement), [
            'amount' => '4500', 'currency_code' => 'EUR', 'period' => 'monthly', 'is_gross' => true, 'payout_method' => 'bank', 'effective_from' => '2026-01-01',
        ])->assertSessionHasNoErrors();

        // Overlapping pay periods are refused.
        $this->post(route('compensations.store', $engagement), [
            'amount' => '5000', 'currency_code' => 'EUR', 'period' => 'monthly', 'is_gross' => true, 'payout_method' => 'bank', 'effective_from' => '2026-03-01',
        ])->assertSessionHasErrors('effective_from');

        $this->assertSame(1, $engagement->compensations()->count());
        $this->assertTrue(Activity::query()->where('log_name', 'people')->where('event', 'created')->exists(), 'pay changes are audited');
    }

    public function test_salary_amounts_need_compensation_view(): void
    {
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();
        $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $engagement->compensations()->create(['amount' => '4000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);

        // HR (no compensation.view) sees the engagement but not the pay.
        $this->actingAs($this->userWithRole(SystemRole::Hr))->get(route('persons.show', $person))
            ->assertInertia(fn ($p) => $p->has('engagements', 1)->where('engagements.0.compensations', null));

        // Auditors hold people.view + compensation.view: they see amounts.
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->get(route('persons.show', $person))
            ->assertInertia(fn ($p) => $p->where('engagements.0.compensations.0.amount', '4000'));

        // HR cannot change pay either.
        $this->actingAs($this->userWithRole(SystemRole::Hr))->post(route('compensations.store', $engagement), [
            'amount' => '1', 'currency_code' => 'EUR', 'period' => 'monthly', 'is_gross' => true, 'payout_method' => 'bank', 'effective_from' => '2027-01-01',
        ])->assertForbidden();
    }

    public function test_scoped_hr_creates_a_person_with_an_engagement(): void
    {
        [$a, $b] = Entity::factory()->count(2)->create();
        $role = Role::create(['name' => 'local-hr', 'label' => 'Local HR']);
        $role->syncPermissions(['people.view', 'people.manage']);
        $hr = User::factory()->withRole($role, $a)->create();

        $this->actingAs($hr)->post(route('persons.store'), ['legal_name' => 'No Engagement'])->assertSessionHasErrors('engagement.entity_id');
        $this->actingAs($hr)->post(route('persons.store'), ['legal_name' => 'Wrong', 'engagement' => ['entity_id' => $b->id, 'type' => 'employment', 'title' => 'x', 'start_date' => '2026-01-01']])->assertForbidden();

        $this->actingAs($hr)->post(route('persons.store'), ['legal_name' => 'New Hire', 'engagement' => ['entity_id' => $a->id, 'type' => 'contractor', 'title' => 'Designer', 'start_date' => '2026-02-01']])
            ->assertSessionHasNoErrors();
        $person = Person::query()->where('legal_name', 'New Hire')->sole();
        $this->assertSame('contractor', $person->engagements()->sole()->type->value);
        $this->actingAs($hr)->get(route('persons.show', $person))->assertOk();
    }

    public function test_an_owner_adds_a_person_without_an_engagement(): void
    {
        $entity = Entity::factory()->create();
        $login = User::factory()->create(['email' => 'ad@example.com']);

        // The hidden engagement section may still arrive with defaults: ignored.
        $this->actingAs($this->owner())->post(route('persons.store'), [
            'legal_name' => 'Alexey Example', 'email' => 'ad@example.com', 'citizenship' => 'RU', 'user_id' => $login->id,
            'engagement' => ['entity_id' => $entity->id, 'type' => 'employment', 'title' => '', 'start_date' => '2026-11-30'],
        ])->assertSessionHasNoErrors();

        $person = Person::query()->where('legal_name', 'Alexey Example')->sole();
        $this->assertSame($login->id, $person->user_id);
        $this->assertSame(0, $person->engagements()->count());
    }

    public function test_engagements_with_pay_cannot_be_deleted(): void
    {
        $entity = Entity::factory()->create();
        $engagement = Engagement::query()->create(['person_id' => Person::factory()->create()->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $engagement->compensations()->create(['amount' => '4000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);

        $this->actingAs($this->owner())->delete(route('engagements.destroy', $engagement))->assertSessionHasErrors('engagement');
        $this->assertNotNull($engagement->fresh());
    }

    public function test_portal_shows_own_pay_and_handles_payout_requests(): void
    {
        $entity = Entity::factory()->create();
        $user = User::factory()->create(['email' => 'me@example.com']);
        $person = Person::factory()->create(['email' => 'me@example.com']);
        $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $engagement->compensations()->create(['amount' => '3000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);

        // Signing in links the login to the person with the same email.
        $this->post(route('login.store'), ['email' => 'me@example.com', 'password' => 'password']);
        $this->assertSame($user->id, $person->fresh()->user_id);

        $this->actingAs($user->fresh())->get(route('portal'))->assertInertia(fn ($p) => $p->component('portal/index')->where('engagements.0.compensations.0.amount', '3000'));

        $this->actingAs($user->fresh())->put(route('portal.payout'), ['iban' => 'PT50 0002 0123 1234 5678 9015 4'])->assertSessionHasNoErrors();
        $this->assertNull($person->fresh()->payout_details);
        $this->assertSame('PT50 0002 0123 1234 5678 9015 4', $person->fresh()->payout_pending['iban']);

        $this->actingAs($this->owner())->post(route('persons.payout', $person), ['approve' => true, 'pending_at' => $person->fresh()->payout_pending_at->toIso8601String()])->assertSessionHasNoErrors();
        $this->assertSame('PT50 0002 0123 1234 5678 9015 4', $person->fresh()->payout_details['iban']);
        $this->assertNull($person->fresh()->payout_pending);
        $this->assertStringNotContainsString('PT50', (string) DB::table('persons')->value('payout_details'), 'encrypted at rest');
    }
}
