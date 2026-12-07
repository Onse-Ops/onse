<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Enums\TimeOffStatus;
use App\Models\CalendarEvent;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Holiday;
use App\Models\Person;
use App\Models\TimeOffRequest;
use App\Models\User;
use App\Notifications\TimeOffChanged;
use App\People\TimeOff\LeaveBalance;
use App\People\TimeOff\WorkCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Finance\LedgerTestCase;

/** People calendar: company policy, time off and who decides it, birthdays, events. */
class TimeOffTest extends LedgerTestCase
{
    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-01 09:00'));
        $this->entity = $this->entity();
        $this->entity->forceFill(['annual_leave_days' => '22', 'leave_carry_over_days' => '5'])->save();
    }

    /** A person with a login, working for the company (optionally under a manager). */
    private function employee(string $name, ?Person $manager = null, string $start = '2025-01-01', ?Entity $entity = null): Person
    {
        $user = $this->userWithRole(SystemRole::Employee);
        $person = Person::factory()->create(['legal_name' => $name, 'user_id' => $user->id]);
        Engagement::query()->create(['person_id' => $person->id, 'entity_id' => ($entity ?? $this->entity)->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => $start, 'manager_person_id' => $manager?->id]);

        return $person;
    }

    private function as(Person $person): static
    {
        return $this->actingAs(User::query()->findOrFail($person->user_id));
    }

    /** @param  array<string, mixed>  $extra */
    private function ask(Person $person, string $from, string $to, array $extra = []): TimeOffRequest
    {
        $this->as($person)->post(route('time-off.store'), ['entity_id' => $this->entity->id, 'type' => 'vacation', 'start_date' => $from, 'end_date' => $to, ...$extra])
            ->assertSessionHasNoErrors();

        return TimeOffRequest::query()->latest('id')->firstOrFail();
    }

    public function test_leave_counts_working_days_without_holidays(): void
    {
        Holiday::query()->create(['entity_id' => $this->entity->id, 'date' => '2020-06-10', 'name' => 'Portugal Day', 'recurring' => true]);
        Holiday::query()->create(['entity_id' => $this->entity->id, 'date' => '2025-06-12', 'name' => 'Last year only']);

        // Mon 8 – Sun 14 June 2026: 5 weekdays, minus the 10th.
        $this->assertSame('4', (string) WorkCalendar::days($this->entity, CarbonImmutable::parse('2026-06-08'), CarbonImmutable::parse('2026-06-14')));
        // Half days at both ends.
        $this->assertSame('3.0', (string) WorkCalendar::days($this->entity, CarbonImmutable::parse('2026-06-08'), CarbonImmutable::parse('2026-06-12'), true, true));
        $this->assertSame('0.5', (string) WorkCalendar::days($this->entity, CarbonImmutable::parse('2026-06-09'), CarbonImmutable::parse('2026-06-09'), true));
        // A six-day week.
        $this->entity->forceFill(['work_week' => [1, 2, 3, 4, 5, 6]])->save();
        $this->assertSame('5', (string) WorkCalendar::days($this->entity, CarbonImmutable::parse('2026-06-08'), CarbonImmutable::parse('2026-06-14')));
    }

    public function test_the_balance_is_prorated_and_carries_over_up_to_the_limit(): void
    {
        $jane = $this->employee('Jane', start: '2026-07-01');
        // From 1 July: 184/365 × 22 = 11.09 → 11.
        $this->assertSame('11.0', LeaveBalance::for($jane, $this->entity, 2026)['allowance'] ?? null);

        $bob = $this->employee('Bob');
        TimeOffRequest::query()->create(['person_id' => $bob->id, 'entity_id' => $this->entity->id, 'type' => 'vacation', 'start_date' => '2025-08-04', 'end_date' => '2025-08-15', 'days' => '10', 'status' => 'approved']);
        $balance = LeaveBalance::for($bob, $this->entity, 2026);
        // 12 unused last year, at most 5 carried over.
        $this->assertSame(['22.0', '5.0', '27.0'], [$balance['allowance'] ?? null, $balance['carriedOver'] ?? null, $balance['remaining'] ?? null]);

        // Their own allowance wins over the company's.
        Engagement::query()->where('person_id', $bob->id)->update(['annual_leave_days' => '25']);
        $this->assertSame('25.0', LeaveBalance::for($bob, $this->entity, 2026)['allowance'] ?? null);

        // A company that doesn't track leave.
        $this->entity->forceFill(['annual_leave_days' => null])->save();
        Engagement::query()->update(['annual_leave_days' => null]);
        $this->assertNull(LeaveBalance::for($bob, $this->entity, 2026));
    }

    public function test_the_manager_decides_and_colleagues_only_see_away(): void
    {
        Notification::fake();
        $boss = $this->employee('Boss');
        $jane = $this->employee('Jane', $boss);
        $colleague = $this->employee('Colleague');

        $request = $this->ask($jane, '2026-06-15', '2026-06-19', ['note' => 'Beach']);
        $this->assertSame(TimeOffStatus::Requested, $request->status);
        $this->assertSame('5.0', (string) $request->days);
        Notification::assertSentTo(User::query()->findOrFail($boss->user_id), TimeOffChanged::class, fn (TimeOffChanged $n) => $n->what === 'requested');

        // Not her own, and not a colleague's.
        $this->as($jane)->post(route('time-off.decide', $request), ['approve' => true])->assertForbidden();
        $this->as($colleague)->post(route('time-off.decide', $request), ['approve' => true])->assertForbidden();
        // A colleague doesn't see a pending request.
        $this->as($colleague)->get(route('people.calendar', ['month' => '2026-06']))->assertInertia(fn ($p) => $p->where('items', fn ($items) => collect($items)->where('kind', 'leave')->isEmpty()));

        $this->as($boss)->get(route('portal'))->assertInertia(fn ($p) => $p->where('toDecide.0.id', $request->id)->where('toDecide.0.typeLabel', 'Vacation'));
        $this->as($boss)->post(route('time-off.decide', $request), ['approve' => true, 'note' => 'Enjoy'])->assertSessionHasNoErrors();
        $this->assertSame(TimeOffStatus::Approved, $request->fresh()->status);
        Notification::assertSentOnDemand(TimeOffChanged::class, fn (TimeOffChanged $n, array $c, AnonymousNotifiable $to) => $n->what === 'approved');

        // Approved: on everyone's calendar, as "Away" for colleagues.
        $this->as($colleague)->get(route('people.calendar', ['month' => '2026-06']))->assertInertia(fn ($p) => $p
            ->where('items', fn ($items) => ($leave = collect($items)->firstWhere('kind', 'leave')) !== null && $leave['type'] === null && $leave['note'] === null && $leave['person']['name'] === 'Jane'));
        // 22 this year + 5 carried over from last year − 5 taken.
        $this->assertSame('22.0', LeaveBalance::for($jane, $this->entity, 2026)['remaining'] ?? null);
    }

    public function test_sick_leave_is_named_to_hr_only_and_hr_decides_without_a_manager(): void
    {
        $boss = $this->employee('Boss');
        $jane = $this->employee('Jane', $boss);
        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);

        // HR records a sick day phoned in: booked straight away.
        $this->actingAs($hr)->post(route('time-off.store'), ['person_id' => $jane->id, 'entity_id' => $this->entity->id, 'type' => 'sick', 'start_date' => '2026-06-02', 'end_date' => '2026-06-02'])->assertSessionHasNoErrors();
        $sick = TimeOffRequest::query()->latest('id')->firstOrFail();
        $this->assertSame(TimeOffStatus::Approved, $sick->status);

        $this->as($boss)->get(route('people.calendar', ['month' => '2026-06']))->assertInertia(fn ($p) => $p->where('items', fn ($items) => collect($items)->firstWhere('id', $sick->id)['type'] === null));
        $this->actingAs($hr)->get(route('people.calendar', ['month' => '2026-06']))->assertInertia(fn ($p) => $p->where('items', fn ($items) => collect($items)->firstWhere('id', $sick->id)['type'] === 'sick'));

        // Bob has no manager: HR decides.
        $bob = $this->employee('Bob');
        $request = $this->ask($bob, '2026-07-06', '2026-07-07');
        $this->actingAs($hr)->post(route('time-off.decide', $request), ['approve' => false, 'note' => 'Release week'])->assertSessionHasNoErrors();
        $this->assertSame(TimeOffStatus::Rejected, $request->fresh()->status);
    }

    public function test_requests_must_be_within_work_and_not_overlap(): void
    {
        $jane = $this->employee('Jane');
        $this->ask($jane, '2026-06-15', '2026-06-19');

        $this->as($jane)->post(route('time-off.store'), ['entity_id' => $this->entity->id, 'type' => 'vacation', 'start_date' => '2026-06-19', 'end_date' => '2026-06-22'])
            ->assertSessionHasErrors('start_date');
        // A weekend only.
        $this->as($jane)->post(route('time-off.store'), ['entity_id' => $this->entity->id, 'type' => 'vacation', 'start_date' => '2026-06-27', 'end_date' => '2026-06-28'])
            ->assertSessionHasErrors('start_date');
        // A company she doesn't work for.
        $other = $this->entity('OTHER');
        $this->as($jane)->post(route('time-off.store'), ['entity_id' => $other->id, 'type' => 'vacation', 'start_date' => '2026-07-01', 'end_date' => '2026-07-01'])
            ->assertSessionHasErrors('entity_id');
        // Nor for someone else.
        $bob = $this->employee('Bob');
        $this->as($jane)->post(route('time-off.store'), ['person_id' => $bob->id, 'entity_id' => $this->entity->id, 'type' => 'vacation', 'start_date' => '2026-07-01', 'end_date' => '2026-07-01'])
            ->assertForbidden();
    }

    public function test_the_person_cancels_until_it_starts(): void
    {
        $boss = $this->employee('Boss');
        $jane = $this->employee('Jane', $boss);
        $request = $this->ask($jane, '2026-06-15', '2026-06-16');
        $this->as($boss)->post(route('time-off.decide', $request), ['approve' => true]);

        $this->as($jane)->post(route('time-off.cancel', $request))->assertSessionHasNoErrors();
        $this->assertSame(TimeOffStatus::Cancelled, $request->fresh()->status);

        $started = $this->ask($jane, '2026-06-22', '2026-06-23');
        $this->as($boss)->post(route('time-off.decide', $started), ['approve' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-06-22 09:00'));
        $this->as($jane)->post(route('time-off.cancel', $started))->assertSessionHasErrors('request');
        $this->as($boss)->post(route('time-off.cancel', $started))->assertSessionHasNoErrors();
    }

    public function test_birthdays_show_only_when_shared_and_without_the_year(): void
    {
        $jane = $this->employee('Jane');
        $jane->forceFill(['date_of_birth' => '1990-06-20'])->save();
        $colleague = $this->employee('Colleague');

        $birthdays = fn () => $this->as($colleague)->get(route('people.calendar', ['month' => '2026-06']))->assertOk()->inertiaProps('items');
        $this->assertEmpty(collect($birthdays())->where('kind', 'birthday'));

        $this->as($jane)->put(route('portal.profile.update'), ['share_birthday' => true])->assertSessionHasNoErrors();
        $this->assertSame([['kind' => 'birthday', 'person' => ['id' => $jane->id, 'name' => 'Jane'], 'start' => '2026-06-20', 'end' => '2026-06-20']], collect($birthdays())->where('kind', 'birthday')->values()->all());
        $this->assertStringNotContainsString('1990', (string) json_encode($birthdays()));
    }

    public function test_events_and_policy_are_for_people_managers(): void
    {
        $jane = $this->employee('Jane');
        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $event = ['entity_id' => $this->entity->id, 'title' => 'Offsite', 'kind' => 'event', 'start_date' => '2026-06-24', 'end_date' => '2026-06-26', 'recurring' => false];

        $this->as($jane)->post(route('people.calendar.events.store'), $event)->assertForbidden();
        // A group-wide event needs people.manage everywhere.
        $this->actingAs($hr)->post(route('people.calendar.events.store'), [...$event, 'entity_id' => null])->assertForbidden();
        $this->actingAs($hr)->post(route('people.calendar.events.store'), $event)->assertSessionHasNoErrors();
        $this->as($jane)->get(route('people.calendar', ['month' => '2026-06']))->assertInertia(fn ($p) => $p->where('items', fn ($items) => collect($items)->firstWhere('kind', 'event')['title'] === 'Offsite'));

        // Yearly events come back.
        CalendarEvent::query()->create(['title' => 'Founding day', 'kind' => 'event', 'start_date' => '2020-06-03', 'recurring' => true]);
        $this->as($jane)->get(route('people.calendar', ['month' => '2026-06']))->assertInertia(fn ($p) => $p->where('items', fn ($items) => collect($items)->contains(fn ($i) => $i['kind'] === 'event' && $i['title'] === 'Founding day' && $i['start'] === '2026-06-03')));

        // Policy and holidays.
        $this->as($jane)->put(route('holding.entities.people-policy.update', $this->entity), ['annual_leave_days' => 30, 'work_week' => [1, 2, 3, 4, 5]])->assertForbidden();
        $this->actingAs($hr)->put(route('holding.entities.people-policy.update', $this->entity), ['annual_leave_days' => 24.5, 'leave_carry_over_days' => 3, 'notice_period_days' => 30, 'work_week' => [5, 1, 2, 3, 4]])->assertSessionHasNoErrors();
        $this->assertSame(['24.5', 30, null], [(string) $this->entity->fresh()->annual_leave_days, $this->entity->fresh()->notice_period_days, $this->entity->fresh()->work_week]);
        $this->actingAs($hr)->post(route('holding.entities.holidays.store', $this->entity), ['date' => '2026-12-25', 'name' => 'Christmas', 'recurring' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('activity_log', ['event' => 'people_policy_updated', 'subject_id' => $this->entity->id]);

        // A range: one holiday a day, shown and deleted as one.
        $this->actingAs($hr)->post(route('holding.entities.holidays.store', $this->entity), ['date' => '2026-12-28', 'end_date' => '2027-01-01', 'name' => 'Winter break', 'recurring' => true])->assertSessionHasNoErrors();
        $this->assertSame(5, Holiday::query()->where('name', 'Winter break')->count());
        // 21–31 Dec: 9 weekdays − Christmas − 28–31 Dec.
        $this->assertSame('4', (string) WorkCalendar::days($this->entity->fresh(), CarbonImmutable::parse('2026-12-21'), CarbonImmutable::parse('2026-12-31')));
        $this->actingAs($hr)->post(route('holding.entities.holidays.store', $this->entity), ['date' => '2026-07-01', 'end_date' => '2026-08-15', 'name' => 'Too long'])->assertSessionHasErrors('end_date');
        $winter = null;
        $this->actingAs($hr)->get(route('holding.entities.show', $this->entity))->assertInertia(function ($p) use (&$winter) {
            $winter = collect($p->toArray()['props']['peoplePolicy']['holidays'])->firstWhere('name', 'Winter break');
        });
        $this->assertSame(['2026-12-28', '2027-01-01', 5], [$winter['from'] ?? null, $winter['to'] ?? null, count($winter['ids'] ?? [])]);
        $this->actingAs($hr)->delete(route('holding.entities.holidays.destroy', [$this->entity, $winter['ids'][2]]))->assertSessionHasNoErrors();
        $this->assertSame(0, Holiday::query()->where('name', 'Winter break')->count());
        $this->actingAs($hr)->get(route('holding.entities.show', $this->entity))->assertInertia(fn ($p) => $p->where('peoplePolicy.holidays.0.name', 'Christmas')->where('peoplePolicy.canEdit', true));
    }
}
