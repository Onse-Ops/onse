<?php

namespace Tests\Feature\Modules;

use App\Enums\SystemRole;
use App\Invoicing\Invoices;
use App\Models\Agreement;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\ExpectedPayment;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\Role;
use App\Models\TimeOffRequest;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Notifications\ServiceMayBeBlocked;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finance\LedgerTestCase;

/** Settings → Modules: who may switch, what blocks it, and coming back after a break. */
class ModuleSettingsTest extends LedgerTestCase
{
    private Entity $company;

    private MoneyAccount $bank;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-10 09:00'));
        $this->company = $this->entity('ALPHA');
        $this->bank = $this->moneyAccount($this->company);
        $this->owner = $this->owner();
    }

    /** @param  array<string, mixed>  $more */
    private function turn(Module $module, bool $on, array $more = [], ?User $by = null): TestResponse
    {
        $response = $this->actingAs(($by ?? $this->owner)->fresh())->put(route('modules.update', $module), ['on' => $on, ...$more]);
        $this->app->forgetScopedInstances();

        return $response;
    }

    /** @return array<string, mixed> what the page says about the module */
    private function row(Module $module): array
    {
        $props = $this->actingAs($this->owner->fresh())->get(route('modules.index'))->assertOk()->inertiaProps();
        $this->app->forgetScopedInstances();

        return collect($props['list'])->keyBy('key')[$module->value];
    }

    private function bill(): Invoice
    {
        $invoices = app(Invoices::class);

        return $invoices->issue($invoices->saveDraft([
            'entity_id' => $this->company->id, 'kind' => 'purchase', 'counterparty_id' => Counterparty::query()->create(['name' => 'Acme', 'kind' => 'vendor'])->id, 'reference' => 'R1', 'currency_code' => 'EUR', 'issue_date' => '2026-06-09',
            'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price' => '120', 'gl_account_id' => $this->account($this->company, '6400')->id, 'tax_rate_id' => null]],
        ], $this->owner), $this->owner);
    }

    /** @param  array<string, mixed>  $over */
    private function commitment(array $over = []): Commitment
    {
        $this->actingAs($this->owner)->post(route('finance.commitments.store'), [
            'entity_id' => $this->company->id, 'type' => 'expense', 'description' => 'Hosting', 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->company, '6400')->id, 'amount' => '100', 'every_months' => 1, 'next_date' => '2026-06-12',
            'payment_method' => 'transfer', 'responsible_ids' => [$this->owner->id], ...$over,
        ])->assertSessionHasNoErrors();

        return Commitment::query()->latest('id')->firstOrFail();
    }

    public function test_only_owners_open_and_use_it(): void
    {
        $this->get(route('modules.index'))->assertRedirect(route('login'));
        $this->put(route('modules.update', Module::Equity), ['on' => false])->assertRedirect(route('login'));

        $admin = Role::create(['name' => 'admin', 'label' => 'Admin']);
        $admin->syncPermissions(['settings.manage', 'users.manage', 'entities.manage']);
        foreach ([User::factory()->withRole($admin)->create(), $this->userWithRole(SystemRole::Finance), $this->userWithRole(SystemRole::Employee)] as $user) {
            $this->actingAs($user)->get(route('modules.index'))->assertForbidden();
            $this->turn(Module::Equity, false, [], $user)->assertForbidden();
        }
        $this->assertNull(Settings::get(Modules::KEY));

        $this->turn(Module::Equity, false)->assertRedirect(route('modules.index'))->assertSessionHasNoErrors();
        $this->assertSame(['equity' => false], Settings::get(Modules::KEY));
        $this->assertFalse($this->row(Module::Equity)['on']);
        $this->get(route('equity.index'))->assertNotFound();
    }

    public function test_the_request_must_say_on_or_off_for_a_module_there_is(): void
    {
        $this->actingAs($this->owner)->put('/settings/modules/ledger', ['on' => false])->assertNotFound();
        $this->put(route('modules.update', Module::Equity), [])->assertSessionHasErrors('on');
        $this->put(route('modules.update', Module::Equity), ['on' => 'maybe'])->assertSessionHasErrors('on');
        $this->assertNull(Settings::get(Modules::KEY));
    }

    public function test_it_is_refused_in_the_demo(): void
    {
        config(['onse.demo' => true]);
        $this->turn(Module::Equity, false)->assertRedirect();
        $this->assertNull(Settings::get(Modules::KEY));
    }

    public function test_the_page_lists_every_module_with_what_it_needs(): void
    {
        $props = $this->actingAs($this->owner)->get(route('modules.index'))->inertiaProps();
        $this->assertSame(array_column(Module::cases(), 'value'), array_column($props['list'], 'key'));
        foreach ($props['list'] as $row) {
            $this->assertNotSame('', $row['description']);
            $this->assertTrue($row['on']);
        }
        $this->assertSame([['Payroll'], []], [$this->row(Module::Employment)['usedBy'], $this->row(Module::Payroll)['needsOff']]);

        $this->turn(Module::Payroll, false)->assertSessionHasNoErrors();
        $this->turn(Module::Employment, false)->assertSessionHasNoErrors();
        $this->assertSame([[], [Module::Employment->label()], [Module::Employment->label()]], [$this->row(Module::Employment)['usedBy'], $this->row(Module::Payroll)['needsOff'], $this->row(Module::Payroll)['needs']]);
    }

    public function test_what_it_needs_is_turned_on_with_it_only_when_asked(): void
    {
        $this->turn(Module::Employment, false)->assertSessionHasErrors('module');
        $this->turn(Module::Payroll, false);
        $this->turn(Module::Employment, false)->assertSessionHasNoErrors();

        $this->turn(Module::Payroll, true)->assertSessionHasErrors('module');
        $this->assertFalse(Modules::on(Module::Employment));
        $this->app->forgetScopedInstances();

        $this->turn(Module::Payroll, true, ['with_needed' => true])->assertSessionHasNoErrors();
        $this->assertTrue(Modules::on(Module::Employment) && Modules::on(Module::Payroll));
        $this->assertSame(2, DB::table('activity_log')->where('event', 'module_turned_on')->count(), 'one line each');

        // Never the other way: turning off takes nothing else along.
        $this->app->forgetScopedInstances();
        $this->turn(Module::Employment, false, ['with_needed' => true])->assertSessionHasErrors('module');
    }

    /** @return iterable<string, array{Module, \Closure(self): Model, string, string, list<string>}> what makes the work, its route, its name, statuses that let go */
    public static function work(): iterable
    {
        $run = fn (string $status) => function (self $t) use ($status): Model {
            $run = PayrollRun::query()->create(['entity_id' => $t->company->id, 'period' => '2026-05-01']);
            $run->forceFill(['status' => $status])->save();

            return $run;
        };
        yield 'a submitted payroll' => [Module::Payroll, $run('submitted'), 'payroll.show', '2026-05, ALPHA', ['draft', 'paid']];
        yield 'an approved payroll not fully paid' => [Module::Payroll, $run('approved'), 'payroll.show', '2026-05, ALPHA', ['draft', 'paid']];
        yield 'an unpaid bill' => [Module::Invoicing, fn (self $t) => $t->bill(), 'finance.invoices.show', 'Acme, ALPHA', ['draft', 'paid', 'cancelled']];
        $agreement = fn (string $status) => function (self $t) use ($status): Model {
            $a = Agreement::query()->create(['entity_id' => $t->company->id, 'person_id' => Person::factory()->create(['legal_name' => 'Anna Koval', 'preferred_name' => null])->id, 'type' => 'nda', 'title' => 'NDA', 'auto_renew' => false, 'sequential' => true]);
            $a->forceFill(['status' => $status])->save();

            return $a;
        };
        yield 'an agreement nobody signed yet' => [Module::Agreements, $agreement('sent'), 'people.agreements.show', 'NDA, Anna Koval', ['draft', 'signed', 'declined', 'void']];
        yield 'an agreement signed by some' => [Module::Agreements, $agreement('partially_signed'), 'people.agreements.show', 'NDA, Anna Koval', ['signed']];
        yield 'a time-off request' => [Module::Employment, fn (self $t) => TimeOffRequest::query()->create([
            'person_id' => Person::factory()->create(['legal_name' => 'Anna Koval', 'preferred_name' => null])->id, 'entity_id' => $t->company->id,
            'type' => 'vacation', 'start_date' => '2026-07-06', 'end_date' => '2026-07-10', 'days' => '5', 'status' => 'requested',
        ]), 'people.calendar', 'Anna Koval, 2026-07-06', ['approved', 'rejected', 'cancelled']];
    }

    /**
     * @param  \Closure(self): Model  $make
     * @param  list<string>  $done
     */
    #[DataProvider('work')]
    public function test_unfinished_work_blocks_turning_it_off(Module $module, \Closure $make, string $route, string $name, array $done): void
    {
        foreach ($module->requiredBy() as $dependent) {
            $this->turn($dependent, false)->assertSessionHasNoErrors();
        }
        $work = $make($this);

        $open = $this->row($module)['openWork'];
        $this->assertSame(1, $open['total']);
        $this->assertStringContainsString($name, $open['items'][0]['label']);
        $this->assertStringStartsWith($route === 'people.calendar' ? route($route) : route($route, $work), $open['items'][0]['url']);
        $this->get($open['items'][0]['url'])->assertOk();

        $this->turn($module, false)->assertSessionHasErrors('module');
        $this->assertTrue(Modules::on($module));
        $this->app->forgetScopedInstances();

        foreach ($done as $status) {
            $work->newQuery()->whereKey($work->getKey())->update(['status' => $status]);
            $this->assertSame(0, $this->row($module)['openWork']['total'], $status);
        }
        $this->turn($module, false)->assertSessionHasNoErrors();
        $this->assertFalse(Modules::on($module));
    }

    public function test_a_long_list_says_how_many_there_are(): void
    {
        foreach (range(1, 7) as $month) {
            PayrollRun::query()->create(['entity_id' => $this->company->id, 'period' => "2026-0{$month}-01"])->forceFill(['status' => 'submitted'])->save();
        }
        $open = $this->row(Module::Payroll)['openWork'];
        $this->assertSame([7, 5], [$open['total'], count($open['items'])]);
        $this->assertStringContainsString('2026-01', $open['items'][0]['label'], 'the oldest first');
    }

    public function test_an_issued_credit_note_blocks_nothing(): void
    {
        $this->bill()->forceFill(['type' => 'credit_note'])->save();

        $this->assertSame(0, $this->row(Module::Invoicing)['openWork']['total']);
    }

    public function test_commitments_go_on_from_today_after_a_break(): void
    {
        Notification::fake();
        $drafting = $this->commitment();
        $drafting->forceFill(['creates_drafts' => true])->save();
        $ending = $this->commitment(['description' => 'Lease', 'end_date' => '2026-08-01']);
        $quarterly = $this->commitment(['description' => 'Audit', 'next_date' => '2026-06-30', 'every_months' => 3]);

        $this->turn(Module::Commitments, false)->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::parse('2026-09-20 09:00'));
        $this->artisan('commitments:run')->assertSuccessful();
        $this->turn(Module::Commitments, true)->assertSessionHasNoErrors();

        $this->assertSame(['2026-10-12', '2026-09-30'], [$drafting->fresh()->next_date->toDateString(), $quarterly->fresh()->next_date->toDateString()]);
        $this->assertFalse($ending->fresh()->is_active, 'it ended during the break');
        $days = fn (Commitment $c) => ExpectedPayment::query()->where('commitment_id', $c->id)->where('status', 'open')->orderBy('due_on')->get()->map(fn ($p) => $p->due_on->toDateString())->all();
        // What was laid out before the break stays for people to answer; the calendar is ready without waiting for the night.
        $this->assertSame(['2026-06-12', '2026-07-12', '2026-09-12', '2026-10-12', '2026-11-12'], $days($drafting));

        $this->artisan('commitments:run')->assertSuccessful();
        $this->artisan('payments:alerts')->assertSuccessful();
        $this->assertSame(0, JournalEntry::query()->count(), 'no drafts for the months in between');
        Notification::assertNotSentTo($this->owner, ServiceMayBeBlocked::class);

        // From here on as usual.
        $this->travelTo(CarbonImmutable::parse('2026-10-12 09:00'));
        $this->artisan('commitments:run')->assertSuccessful();
        $this->artisan('payments:alerts')->assertSuccessful();
        $this->assertSame(1, JournalEntry::query()->count());
        Notification::assertSentToTimes($this->owner, ServiceMayBeBlocked::class, 1);
    }

    public function test_a_payment_that_can_still_be_saved_is_urgent_after_a_break(): void
    {
        Notification::fake();
        $this->commitment(['grace_days' => 10]);
        $this->turn(Module::Commitments, false);
        $this->travelTo(CarbonImmutable::parse('2026-06-15 09:00'));
        $this->turn(Module::Commitments, true);

        // Due on the 12th, blocked from the 22nd: the warning is still to come.
        $this->artisan('payments:alerts')->assertSuccessful();
        Notification::assertNotSentTo($this->owner, ServiceMayBeBlocked::class);
        $this->travelTo(CarbonImmutable::parse('2026-06-21 09:00'));
        $this->artisan('payments:alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->owner, ServiceMayBeBlocked::class, 1);
    }

    /** Dates are laid out 60 days ahead: one due late in a long break was never there. */
    public function test_a_payment_due_late_in_a_long_break_is_not_missed(): void
    {
        Notification::fake();
        $commitment = $this->commitment(['grace_days' => 14]);
        $this->turn(Module::Commitments, false);
        $this->travelTo(CarbonImmutable::parse('2026-09-20 09:00'));
        $this->turn(Module::Commitments, true);
        $this->assertTrue(ExpectedPayment::query()->where('commitment_id', $commitment->id)->whereDate('due_on', '2026-09-12')->exists());

        $this->travelTo(CarbonImmutable::parse('2026-09-25 09:00'));
        $this->artisan('payments:alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->owner, ServiceMayBeBlocked::class, 1);
    }

    public function test_payout_details_waiting_for_approval_block_employment(): void
    {
        $person = Person::factory()->create(['legal_name' => 'Anna Koval', 'preferred_name' => null]);
        $person->forceFill(['payout_pending' => ['iban' => 'PT50'], 'payout_pending_at' => now()])->save();
        $this->turn(Module::Payroll, false)->assertSessionHasNoErrors();

        $this->assertSame(['total' => 1, 'items' => [['label' => 'Payout details: Anna Koval', 'url' => route('persons.show', $person)]]], $this->row(Module::Employment)['openWork']);
        $this->turn(Module::Employment, false)->assertSessionHasErrors('module');

        $person->forceFill(['payout_pending' => null, 'payout_pending_at' => null])->save();
        $this->turn(Module::Employment, false)->assertSessionHasNoErrors();
    }

    public function test_turning_on_what_is_on_changes_nothing(): void
    {
        $commitment = $this->commitment();
        $commitment->forceFill(['next_date' => '2026-06-01', 'creates_drafts' => true])->save();

        $this->turn(Module::Commitments, true)->assertSessionHasNoErrors();
        $this->assertSame('2026-06-01', $commitment->fresh()->next_date->toDateString(), 'its drafts are still to come');
        $this->assertNull(Settings::get(Modules::KEY)['commitments'] ?? null);
    }

    public function test_entries_of_invoices_stay_protected_while_invoices_are_off(): void
    {
        $bill = $this->bill();
        $entry = JournalEntry::query()->findOrFail($bill->journal_entry_id);
        $bill->forceFill(['status' => 'paid'])->save();
        $this->turn(Module::Invoicing, false)->assertSessionHasNoErrors();

        $this->actingAs($this->owner->fresh())->post(route('finance.transactions.reverse', $entry), ['date' => '2026-06-10']);
        $this->assertNull($entry->fresh()->reversedBy);
    }

    public function test_the_role_form_names_modules_that_are_off_and_still_granted(): void
    {
        $role = Role::create(['name' => 'hr2', 'label' => 'HR 2']);
        $role->syncPermissions(['finance.view', 'payroll.view', 'payroll.approve', 'equity.view']);
        $hidden = function (Role $role): array {
            $found = $this->actingAs($this->owner->fresh())->get(route('admin.roles.edit', $role))->assertOk()->inertiaProps()['role']['hiddenModules'];
            $this->app->forgetScopedInstances();

            return $found;
        };
        $this->assertSame([], $hidden($role));

        $this->turn(Module::Payroll, false);
        $this->turn(Module::Budgets, false);
        $this->assertSame([Module::Payroll->label()], $hidden($role));
        $this->assertSame([], $hidden(Role::findByName(SystemRole::Owner)));
    }
}
