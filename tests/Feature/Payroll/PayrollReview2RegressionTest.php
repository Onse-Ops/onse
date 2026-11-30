<?php

namespace Tests\Feature\Payroll;

use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\SetPayTool;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\PayrollRun;
use App\Models\Person;
use Brick\Math\BigDecimal;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the second payroll review. */
class PayrollReview2RegressionTest extends LedgerTestCase
{
    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity('OPS');
    }

    /** @param array<string, mixed> $extra */
    private function engagement(Person $p, string $type = 'employment', array $extra = []): Engagement
    {
        return Engagement::query()->create(['person_id' => $p->id, 'entity_id' => $this->entity->id, 'type' => $type, 'title' => 'Engineer', 'start_date' => '2026-01-01', ...$extra]);
    }

    private function draftRun(string $month = '2026-03'): PayrollRun
    {
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => $month])->assertSessionHasNoErrors();

        return PayrollRun::query()->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payForm(Compensation $c, array $extra = []): array
    {
        return ['amount' => (string) $c->amount, 'currency_code' => $c->currency_code, 'period' => $c->period->value, 'is_gross' => $c->is_gross, 'payout_method' => $c->payout_method,
            'effective_from' => $c->effective_from->toDateString(), 'effective_to' => $c->effective_to?->toDateString(), ...$extra];
    }

    public function test_mcp_set_pay_cannot_end_pay_inside_an_approved_month(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $p = Person::factory()->create(['email' => 'x@example.com']);
        $c = $this->engagement($p)->compensations()->create(['amount' => '3000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $run = $this->draftRun();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();

        OnseServer::actingAs($owner)->tool(SetPayTool::class, ['items' => [
            ['entity' => 'OPS', 'person' => 'x@example.com', 'amount' => '3500', 'currency' => 'EUR', 'effective_from' => '2026-03-10', 'end_current' => true],
        ]])->assertSee('"failed":1')->assertSee('effective_to');
        $this->assertNull($c->fresh()->effective_to);
        $this->assertSame(1, Compensation::query()->count(), 'the new pay is rolled back with the item');

        // After the paid month it is fine.
        OnseServer::actingAs($owner)->tool(SetPayTool::class, ['items' => [
            ['entity' => 'OPS', 'person' => 'x@example.com', 'amount' => '3500', 'currency' => 'EUR', 'effective_from' => '2026-04-01', 'end_current' => true],
        ]])->assertSee('"ok":1');
        $this->assertSame('2026-03-31', Compensation::query()->findOrFail($c->id)->effective_to?->toDateString());
    }

    public function test_pay_in_a_submitted_run_cannot_change_until_it_is_returned_to_draft(): void
    {
        $this->actingAs($this->owner());
        $c = $this->engagement(Person::factory()->create())->compensations()->create(['amount' => '3000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $run = $this->draftRun();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();

        $message = __('This pay is used in the payroll for :months, which is waiting for approval. Return that payroll to draft (or reopen it) first.', ['months' => '2026-03']);
        $this->put(route('compensations.update', $c), $this->payForm($c, ['amount' => '3300']))->assertSessionHasErrors(['compensation' => $message]);
        $this->put(route('compensations.update', $c), $this->payForm($c, ['effective_to' => '2026-03-15']))->assertSessionHasErrors(['compensation' => $message]);
        $this->delete(route('compensations.destroy', $c))->assertSessionHasErrors('compensation');
        // An end date after the month does not change it.
        $this->put(route('compensations.update', $c), $this->payForm($c, ['effective_to' => '2026-06-30']))->assertSessionHasNoErrors();
        $this->assertSame('3000', (string) BigDecimal::of($c->fresh()->amount)->strippedOfTrailingZeros());

        $this->post(route('payroll.return', $run))->assertSessionHasNoErrors();
        $this->put(route('compensations.update', $c->fresh()), $this->payForm($c->fresh(), ['amount' => '3300']))->assertSessionHasNoErrors();
    }

    public function test_approval_refuses_pay_that_changed_after_the_calculation(): void
    {
        $this->actingAs($this->owner());
        $p = Person::factory()->create(['legal_name' => 'Rita Raise', 'preferred_name' => null]);
        $e = $this->engagement($p);
        $c = $e->compensations()->create(['amount' => '3000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $run = $this->draftRun();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        // Changed behind the run's back (e.g. a raise recorded mid-month, or a direct edit).
        $c->update(['effective_to' => '2026-03-15']);
        $e->compensations()->create(['amount' => '3600', 'currency_code' => 'EUR', 'effective_from' => '2026-03-16']);

        $this->post(route('payroll.approve', $run))->assertSessionHasErrors(['run' => __('The pay of :names changed after this payroll was calculated. Return it to draft and recalculate.', ['names' => 'Rita Raise'])]);
        $this->assertSame('submitted', $run->fresh()->status->value);
        $this->assertNull($run->fresh()->accrual_entry_id);

        $this->post(route('payroll.return', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.regenerate', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
        $this->assertSame('approved', $run->fresh()->status->value);
    }

    public function test_hand_entered_pay_can_be_marked_nothing_this_month_and_stays_after_recalculation(): void
    {
        $this->actingAs($this->owner());
        $this->engagement(Person::factory()->create(['legal_name' => 'Zoe Monthly', 'preferred_name' => null]))->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $hourly = Person::factory()->create(['legal_name' => 'Hank Hourly', 'preferred_name' => null]);
        $this->engagement($hourly, 'contractor')->compensations()->create(['amount' => '45', 'currency_code' => 'EUR', 'period' => 'hourly', 'effective_from' => '2026-01-01']);
        $run = $this->draftRun();
        $line = $run->lines()->where('person_id', $hourly->id)->sole();

        // Lines are sorted by name: Hank first.
        $this->get(route('payroll.show', $run))->assertInertia(fn ($page) => $page->where('run.lines.0.id', $line->id)->where('run.lines.0.entryRequired', true)->where('run.lines.1.entryRequired', false));
        $this->post(route('payroll.submit', $run))->assertSessionHasErrors('run');

        $this->put(route('payroll.lines.update', $line), ['skipped' => true, 'note' => 'No hours'])->assertSessionHasNoErrors();
        $this->assertTrue($line->fresh()->skipped);
        // Recalculating keeps the line and the choice.
        $this->post(route('payroll.regenerate', $run))->assertSessionHasNoErrors();
        $this->assertTrue($run->lines()->where('person_id', $hourly->id)->sole()->skipped);

        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
    }

    public function test_the_hourly_part_of_a_mixed_month_still_needs_an_amount(): void
    {
        $this->actingAs($this->owner());
        $p = Person::factory()->create(['legal_name' => 'Mia Mixed', 'preferred_name' => null]);
        $e = $this->engagement($p);
        $e->compensations()->create(['amount' => '3100', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01', 'effective_to' => '2026-03-15']);
        $e->compensations()->create(['amount' => '40', 'currency_code' => 'EUR', 'period' => 'hourly', 'effective_from' => '2026-03-16']);
        $run = $this->draftRun();
        $line = $run->lines()->sole();
        $this->assertTrue(BigDecimal::of($line->base)->isPositive(), 'the monthly half is calculated');

        $this->post(route('payroll.submit', $run))->assertSessionHasErrors(['run' => __('Enter the amounts for :names, or tick “Nothing to enter this month” on their lines.', ['names' => 'Mia Mixed'])]);
        // A bonus is not the hours: the base (monthly half + hours) is.
        $this->put(route('payroll.lines.update', $line), ['bonus' => '100'])->assertSessionHasNoErrors();
        $this->post(route('payroll.submit', $run))->assertSessionHasErrors('run');

        $this->put(route('payroll.lines.update', $line), ['base' => '2200', 'note' => '1600 + 15 h'])->assertSessionHasNoErrors();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
    }
}
