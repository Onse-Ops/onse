<?php

namespace Tests\Feature\Payroll;

use App\Models\Engagement;
use App\Models\Entity;
use App\Models\PayrollRun;
use App\Models\Person;
use App\People\AgreementRenderer;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the people / payroll QA pass. */
class PayrollQaRegressionTest extends LedgerTestCase
{
    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity('OPS');
    }

    /** @param array<string, mixed> $extra */
    private function engagement(Person $p, string $type = 'employment', array $extra = [], ?Entity $entity = null): Engagement
    {
        return Engagement::query()->create(['person_id' => $p->id, 'entity_id' => ($entity ?? $this->entity)->id, 'type' => $type, 'title' => 'Engineer', 'start_date' => '2026-01-01', ...$extra]);
    }

    private function draftRun(string $month = '2026-03'): PayrollRun
    {
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => $month])->assertSessionHasNoErrors();

        return PayrollRun::query()->latest('id')->firstOrFail();
    }

    private function approve(PayrollRun $run): void
    {
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
    }

    public function test_a_run_settled_at_approval_can_be_reopened(): void
    {
        $this->actingAs($this->owner());
        $this->engagement(Person::factory()->create())->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $run = $this->draftRun();
        $this->put(route('payroll.lines.update', $run->lines()->sole()), ['deduction' => '1000', 'note' => null])->assertSessionHasNoErrors();
        $this->approve($run);
        $this->assertSame('paid', $run->fresh()->status->value);

        $this->post(route('payroll.reopen', $run))->assertSessionHasNoErrors();

        $run->refresh();
        $this->assertSame('draft', $run->status->value);
        $this->assertNull($run->paid_at);
        $this->assertNull($run->accrual_entry_id);
    }

    public function test_pay_used_in_posted_payroll_is_protected(): void
    {
        $this->actingAs($this->owner());
        $e = $this->engagement(Person::factory()->create(), extra: ['start_date' => '2026-03-01']);
        $old = $e->compensations()->create(['amount' => '4000', 'currency_code' => 'EUR', 'effective_from' => '2026-03-01', 'effective_to' => '2026-03-15']);
        $new = $e->compensations()->create(['amount' => '5000', 'currency_code' => 'EUR', 'effective_from' => '2026-03-16']);
        $run = $this->draftRun();
        $this->assertSame('4516.13', (string) BigDecimal::of($run->lines()->sole()->base)->toScale(2));
        $this->approve($run);

        // The pre-raise record is not on the line, but March was paid with it.
        $this->delete(route('compensations.destroy', $old))->assertSessionHasErrors('compensation');
        $this->assertNotNull($old->fresh());

        $base = ['amount' => '5000', 'currency_code' => 'EUR', 'period' => 'monthly', 'is_gross' => true, 'payout_method' => 'bank', 'effective_from' => '2026-03-16', 'effective_to' => null, 'notes' => 'ok'];
        // Amount, start, currency, period cannot change…
        $this->put(route('compensations.update', $new), [...$base, 'amount' => '5500'])->assertSessionHasErrors('compensation');
        $this->put(route('compensations.update', $new), [...$base, 'effective_from' => '2026-03-20'])->assertSessionHasErrors('compensation');
        $this->put(route('compensations.update', $new), [...$base, 'period' => 'annual'])->assertSessionHasErrors('compensation');
        // …nor can the end cut into the paid month.
        $this->put(route('compensations.update', $new), [...$base, 'effective_to' => '2026-03-20'])->assertSessionHasErrors('effective_to');
        // Ending it after the paid month and editing notes is fine.
        $this->put(route('compensations.update', $new), [...$base, 'effective_to' => '2026-04-30'])->assertSessionHasNoErrors();
        $this->assertSame('2026-04-30', $new->fresh()->effective_to->toDateString());

        // After reopening (accrual reversed) the record is free again… except for the draft line that refers to it.
        $this->post(route('payroll.reopen', $run))->assertSessionHasNoErrors();
        $this->put(route('compensations.update', $old), ['amount' => '4100', 'currency_code' => 'EUR', 'period' => 'monthly', 'is_gross' => true, 'payout_method' => 'bank', 'effective_from' => '2026-03-01', 'effective_to' => '2026-03-15'])->assertSessionHasNoErrors();
    }

    public function test_lines_waiting_for_an_amount_block_submission_until_entered_or_removed(): void
    {
        $this->actingAs($this->owner());
        $this->engagement(Person::factory()->create())->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $hourly = Person::factory()->create(['legal_name' => 'Hank Hourly', 'preferred_name' => null]);
        $this->engagement($hourly, 'contractor')->compensations()->create(['amount' => '45', 'currency_code' => 'EUR', 'period' => 'hourly', 'effective_from' => '2026-01-01']);
        $run = $this->draftRun();
        $line = $run->lines()->where('person_id', $hourly->id)->sole();

        $this->post(route('payroll.submit', $run))->assertSessionHasErrors(['run' => __('Enter the amounts for :names, or tick “Nothing to enter this month” on their lines.', ['names' => 'Hank Hourly'])]);
        $this->assertSame('draft', $run->fresh()->status->value);

        // Entering the hours' amount unblocks it…
        $this->put(route('payroll.lines.update', $line), ['base' => '900', 'note' => '20 h'])->assertSessionHasNoErrors();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.return', $run))->assertSessionHasNoErrors();

        // …and so does removing the line on purpose.
        $this->put(route('payroll.lines.update', $line), ['base' => '0', 'note' => null])->assertSessionHasNoErrors();
        $this->post(route('payroll.submit', $run))->assertSessionHasErrors('run');
        $this->delete(route('payroll.lines.destroy', $line))->assertSessionHasNoErrors();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
    }

    public function test_fte_never_scales_pay_and_the_breakdown_says_so(): void
    {
        $this->actingAs($this->owner());
        $this->engagement(Person::factory()->create(), extra: ['fte' => '0.6'])->compensations()->create(['amount' => '3000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $line = $this->draftRun()->lines()->sole();

        $this->assertSame('3000.00', (string) BigDecimal::of($line->base)->toScale(2));
        $this->assertStringContainsString('FTE 0.6 not applied', (string) $line->calculation);
    }

    public function test_ended_engagements_without_end_date_are_not_drafted(): void
    {
        $this->actingAs($this->owner());
        $this->engagement(Person::factory()->create(), extra: ['status' => 'ended'])->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        // Ended mid-month with a date: still paid up to it.
        $leaver = Person::factory()->create();
        $this->engagement($leaver, extra: ['status' => 'ended', 'end_date' => '2026-03-10'])->compensations()->create(['amount' => '3100', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);

        $line = $this->draftRun()->lines()->sole();
        $this->assertSame($leaver->id, $line->person_id);
        $this->assertSame('1000.00', (string) BigDecimal::of($line->base)->toScale(2));
    }

    public function test_ending_an_engagement_requires_its_last_day(): void
    {
        $this->actingAs($this->owner());
        $e = $this->engagement(Person::factory()->create());
        $data = ['entity_id' => $this->entity->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01', 'status' => 'ended', 'fte' => '1'];

        $this->put(route('engagements.update', $e), $data)->assertSessionHasErrors('end_date');
        $this->put(route('engagements.update', $e), [...$data, 'end_date' => '2026-02-28'])->assertSessionHasNoErrors();
        $this->assertSame('ended', $e->fresh()->status->value);
    }

    public function test_draft_command_skips_entities_without_pay(): void
    {
        $this->engagement(Person::factory()->create(), 'advisor');
        $paid = $this->entity('PAID');
        $this->engagement(Person::factory()->create(), entity: $paid)->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        // Pay that ended before the month does not count either.
        $old = $this->entity('OLD');
        $this->engagement(Person::factory()->create(), entity: $old)->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2025-01-01', 'effective_to' => '2026-02-28']);

        $this->assertSame(0, Artisan::call('payroll:draft', ['--month' => '2026-03']));

        $this->assertSame([$paid->id], PayrollRun::query()->pluck('entity_id')->all());
    }

    public function test_amounts_are_formatted_at_the_currency_precision(): void
    {
        $this->assertSame('0.0125', AgreementRenderer::formatAmount(BigDecimal::of('0.012500000000000000'), 'BTC'));
        $this->assertSame('1', AgreementRenderer::formatAmount(BigDecimal::of('1.000000000000000000'), 'BTC'));
        $this->assertSame('4 500.00', AgreementRenderer::formatAmount(BigDecimal::of('4500.000000000000000000'), 'EUR'));
        $this->assertSame('1 234 567.50', AgreementRenderer::formatAmount(BigDecimal::of('1234567.5'), 'EUR'));
    }
}
