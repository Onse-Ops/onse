<?php

namespace Tests\Feature\Payroll;

use App\Models\Engagement;
use App\Models\Entity;
use App\Models\JournalLine;
use App\Models\PayrollRun;
use App\Models\Person;
use Brick\Math\BigDecimal;
use Tests\Feature\Finance\LedgerTestCase;

/** Unpaid lines of an approved payroll can be corrected without reopening it. */
class PayrollCorrectionTest extends LedgerTestCase
{
    private Entity $entity;

    private Person $jane;

    private Person $john;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity();
        $this->jane = Person::factory()->create();
        $this->john = Person::factory()->create();
        $this->actingAs($this->owner());
    }

    private function engage(Person $person, string $amount): Engagement
    {
        $e = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $this->entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => $amount, 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);

        return $e;
    }

    private function balance(string $code, ?Person $person = null): string
    {
        $lines = JournalLine::query()->where('gl_account_id', $this->account($this->entity, $code)->id)
            ->when($person, fn ($q) => $q->where('person_id', $person->id))->get();

        return (string) $lines->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit)->minus($l->credit), BigDecimal::zero())->toScale(2);
    }

    public function test_an_unpaid_line_is_corrected_with_its_own_entry(): void
    {
        $this->engage($this->jane, '1000');
        $johns = $this->engage($this->john, '500');
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
        $janeLine = $run->lines()->where('person_id', $this->jane->id)->sole();
        $johnLine = $run->lines()->where('person_id', $this->john->id)->sole();
        $bank = $this->moneyAccount($this->entity);
        $this->post(route('payroll.pay', $run), ['money_account_id' => $bank->id, 'date' => '2026-12-01', 'items' => [['line_id' => $janeLine->id, 'paid' => '1000']]])->assertSessionHasNoErrors();

        // John's pay was raised after approval: correct his line from the records, plus a bonus.
        $johns->compensations()->sole()->update(['amount' => '700']);
        $this->put(route('payroll.lines.correct', $johnLine), ['bonus' => '50'])->assertSessionHasNoErrors();

        $this->assertSame('750', (string) $johnLine->fresh()->gross()->strippedOfTrailingZeros());
        $this->assertSame('-750.00', $this->balance('2200', $this->john));
        $this->assertSame('1750.00', $this->balance('6100'), 'cost = 1000 + 750');
        $this->assertSame('approved', $run->fresh()->status->value);

        // A paid line is not corrected here.
        $this->put(route('payroll.lines.correct', $janeLine), ['bonus' => '10'])->assertSessionHasErrors('run');

        // Paying John in full settles the run.
        $this->post(route('payroll.pay', $run), ['money_account_id' => $bank->id, 'date' => '2026-12-01', 'items' => [['line_id' => $johnLine->id, 'paid' => '750']]])->assertSessionHasNoErrors();
        $this->assertSame('paid', $run->fresh()->status->value);

        // Reopening (after reversing the payments) takes the correction back too.
        foreach ($run->payments()->get() as $payment) {
            $this->post(route('payroll.payments.reverse', $payment))->assertSessionHasNoErrors();
        }
        $this->post(route('payroll.reopen', $run))->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->balance('6100'));
        $this->assertSame('0.00', $this->balance('2200'));
    }
}
