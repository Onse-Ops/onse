<?php

namespace Tests\Feature\Activity;

use App\Audit\ActivityRecord;
use App\Audit\Audit;
use App\Enums\SystemRole;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> events visible to the user, newest first */
    private function events(User $user, array $query = []): array
    {
        $events = [];
        $this->actingAs($user)->get(route('activity.index', $query))->assertOk()
            ->assertInertia(function ($page) use (&$events) {
                $page->component('activity/index');
                $events = collect($page->toArray()['props']['activities']['data'])->pluck('event')->all();
            });

        return $events;
    }

    public function test_lines_are_tagged_with_area_entity_request_and_people(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create(['code' => 'ACME']);
        $person = Person::factory()->create();

        $this->actingAs($owner)->post(route('engagements.store', $person), [
            'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01', 'status' => 'active', 'fte' => '1',
        ])->assertSessionHasNoErrors();

        $line = ActivityRecord::query()->where('subject_type', (new Engagement)->getMorphClass())->sole();
        $this->assertSame('people', $line->area);
        $this->assertSame($entity->id, $line->entity_id);
        $this->assertSame('web', $line->via);
        $this->assertNotNull($line->request_id);
        $this->assertSame('Engineer', $line->subject_label);
        $this->assertTrue((bool) DB::table('activity_log_people')->where('activity_id', $line->id)->where('person_id', $person->id)->value('own'));

        // An entity's own record is company structure; a month closed on it is finance.
        $this->assertSame('holding', ActivityRecord::query()->where('subject_type', (new Entity)->getMorphClass())->where('event', 'created')->value('area'));
        activity('finance')->performedOn($entity)->event('period_locked')->log('period_locked');
        $this->assertSame('finance', ActivityRecord::query()->where('event', 'period_locked')->value('area'));
    }

    public function test_owner_sees_everything_and_finance_only_its_entities(): void
    {
        $a = Entity::factory()->create();
        $b = Entity::factory()->create();
        $owner = $this->owner();
        $this->actingAs($owner);
        Audit::log('journal_posted', null, ['entity_id' => $a->id], log: 'finance');
        Audit::log('period_locked', null, ['entity_id' => $b->id], log: 'finance');
        Audit::log('roles_changed', $owner);
        Counterparty::query()->create(['name' => 'Global supplier', 'kind' => 'vendor']);

        $finance = $this->userWithRole(SystemRole::Finance, $a);
        $seen = $this->events($finance, ['area' => 'finance']);
        $this->assertContains('journal_posted', $seen);
        $this->assertNotContains('period_locked', $seen);
        // Entity-less finance lines (a shared counterparty) need a global grant.
        $this->assertNotContains('created', $seen);
        $this->assertNotContains('roles_changed', $this->events($finance));

        $all = $this->events($owner);
        foreach (['journal_posted', 'period_locked', 'roles_changed', 'created'] as $event) {
            $this->assertContains($event, $all);
        }
        $this->assertNotEmpty($this->events($this->userWithRole(SystemRole::Finance), ['area' => 'finance']));
    }

    public function test_employees_see_what_concerns_them_with_details_only_when_about_them(): void
    {
        $entity = Entity::factory()->create();
        $employee = $this->userWithRole(SystemRole::Employee);
        $me = Person::factory()->create(['user_id' => $employee->id, 'phone' => '1']);
        $other = Person::factory()->create();
        $hr = $this->userWithRole(SystemRole::Hr);

        $this->actingAs($hr);
        $me->update(['phone' => '2', 'notes' => 'HR only']);
        $other->update(['phone' => '9']);
        // Something concerning everyone on a payroll, figures included.
        activity('payroll')->event('paid')->withProperties(['person_ids' => [], 'total' => '99999'])->log('paid');
        DB::table('activity_log_people')->insert(['activity_id' => ActivityRecord::query()->latest('id')->value('id'), 'person_id' => $me->id, 'own' => false]);
        Audit::log('journal_posted', null, ['entity_id' => $entity->id], log: 'finance');

        $rows = [];
        $this->actingAs($employee)->get(route('activity.index'))->assertInertia(function ($page) use (&$rows) {
            $rows = $page->toArray()['props']['activities']['data'];
        });
        $events = collect($rows)->pluck('event');
        // Their own record and account (created, updated) and the payroll;
        // not the other person's change nor the books.
        $this->assertSame(['paid', 'updated'], $events->take(2)->all());
        $this->assertSame(1, $events->filter(fn ($e) => $e === 'updated')->count());
        $this->assertNotContains('journal_posted', $events);

        $mine = collect($rows)->firstWhere('event', 'updated');
        $this->assertTrue($mine['detail']);
        $this->assertSame('2', $mine['changes']['attributes']['phone']);
        $this->assertArrayNotHasKey('notes', $mine['changes']['attributes']);
        $this->assertNull($mine['subject']['url']);

        $paid = collect($rows)->firstWhere('event', 'paid');
        $this->assertFalse($paid['detail']);
        $this->assertNull($paid['properties']);

        // The portal shows the same, newest first.
        $this->actingAs($employee)->get(route('portal'))->assertInertia(fn ($p) => $p->where('activity.0.event', 'paid')->where('activity.1.event', 'updated'));
    }

    public function test_hr_reads_people_but_not_pay_records_without_compensation_view(): void
    {
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();
        $owner = $this->owner();
        $this->actingAs($owner)->post(route('engagements.store', $person), [
            'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01', 'status' => 'active', 'fte' => '1',
        ]);
        $engagement = Engagement::query()->sole();
        $this->actingAs($owner)->post(route('compensations.store', $engagement), [
            'amount' => '3000', 'currency_code' => 'EUR', 'period' => 'monthly', 'is_gross' => true, 'payout_method' => 'bank', 'effective_from' => '2026-01-01',
        ]);
        $this->assertTrue(ActivityRecord::query()->where('subject_type', 'like', '%Compensation')->exists());

        $hr = $this->userWithRole(SystemRole::Hr, $entity);
        $rows = [];
        $this->actingAs($hr)->get(route('activity.index', ['area' => 'people']))->assertInertia(function ($page) use (&$rows) {
            $rows = $page->toArray()['props']['activities']['data'];
        });
        $types = collect($rows)->pluck('subject.type')->all();
        $this->assertContains('Engagement', $types);
        $this->assertNotContains('Compensation', $types);
    }

    public function test_object_history_and_old_link(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create();
        $this->actingAs($owner);
        $entity->update(['name' => 'Renamed']);
        Audit::log('journal_posted', null, ['entity_id' => $entity->id], log: 'finance');
        Audit::log('roles_changed', $owner);

        $events = $this->events($owner, ['subject' => 'Entity:'.$entity->id]);
        $this->assertContains('updated', $events);
        $this->assertContains('journal_posted', $events);
        $this->assertNotContains('roles_changed', $events);

        $this->get('/admin/audit-log')->assertRedirect('/activity');
    }

    public function test_security_and_archive_actions_are_logged(): void
    {
        $user = User::factory()->create(['password' => 'old-password-123']);
        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'old-password-123', 'password' => 'new-Password-456!', 'password_confirmation' => 'new-Password-456!',
        ]);
        $this->assertSame('auth', ActivityRecord::query()->where('event', 'password_changed')->value('area'));

        $owner = $this->owner();
        $c = Counterparty::query()->create(['name' => 'Old supplier', 'kind' => 'vendor']);
        $this->actingAs($owner)->post(route('finance.counterparties.archive', $c));
        $this->assertSame('Old supplier', ActivityRecord::query()->where('event', 'archived')->value('subject_label'));
    }

    public function test_the_log_is_append_only_on_postgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Postgres trigger.');
        }
        Audit::log('roles_changed', $this->owner());
        $id = ActivityRecord::query()->latest('id')->value('id');

        foreach ([fn () => DB::table('activity_log')->where('id', $id)->update(['event' => 'x']), fn () => DB::table('activity_log')->where('id', $id)->delete()] as $tamper) {
            try {
                DB::transaction($tamper);
                $this->fail('The activity log was changed.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }
}
