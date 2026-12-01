<?php

namespace Tests\Feature\Payroll;

use App\Models\Engagement;
use App\Models\Entity;
use App\Models\ExchangeRate;
use App\Models\JournalLine;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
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

    public function test_pay_added_after_approval_becomes_a_new_line(): void
    {
        $this->rate('USDT', '0.9', '2026-11-27');
        $e = Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => '2000', 'currency_code' => 'USDT', 'effective_from' => '2026-01-01']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $this->post(route('payroll.submit', $run));
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
        $usdt = $this->moneyAccount($this->entity, 'USDT');
        $this->post(route('payroll.pay', $run), ['money_account_id' => $usdt->id, 'date' => '2026-11-27', 'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '2000']]])->assertSessionHasNoErrors();
        $this->assertSame('paid', $run->fresh()->status->value);

        // The second part of the pay, in euros, was added afterwards.
        $e->compensations()->create(['amount' => '1500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $this->post(route('payroll.recalculate', $run))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(2, $run->lines()->count());
        $this->assertSame('approved', $run->fresh()->status->value, 'owes the new line again');
        $this->assertSame('-1500.00', $this->balance('2200', $this->jane));
        $this->assertSame('3300.00', $this->balance('6150'), '1800 (2000 USDT at 0.9) + 1500');

        // Running it again changes nothing.
        $this->post(route('payroll.recalculate', $run))->assertSessionHasNoErrors();
        $this->assertSame('3300.00', $this->balance('6150'));
    }

    public function test_a_missing_rate_says_which_rate_to_enter(): void
    {
        $e = $this->engage($this->jane, '1000');
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-10'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $this->post(route('payroll.submit', $run));
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
        $e->compensations()->create(['amount' => '90000', 'currency_code' => 'RUB', 'effective_from' => '2026-01-01']);

        $this->post(route('payroll.recalculate', $run))->assertSessionHasErrors(['run', 'missing_rate']);
        $this->assertStringStartsWith('RUB|2026-10-31|', session('errors')->first('missing_rate'));
        $this->assertContains('USDT', explode(',', explode('|', session('errors')->first('missing_rate'))[2]));

        // Typed on a phone (comma), quoted against USDT: 1 USDT (0.9 EUR) = 80,5 RUB.
        $this->rate('USDT', '0.9', '2026-10-31');
        $this->post(route('finance.exchange-rates.store'), ['date' => '2026-10-31', 'currency_code' => 'RUB', 'base' => 'USDT', 'per_eur' => '80,5'])->assertSessionHasNoErrors();
        $this->assertSame('0.011180124', (string) BigDecimal::of(ExchangeRate::query()->where('currency_code', 'RUB')->sole()->eur_value)->toScale(9, RoundingMode::HalfUp));
        $this->post(route('payroll.recalculate', $run))->assertSessionHasNoErrors();
        $this->assertSame(2, $run->lines()->count());
    }

    public function test_prorated_stablecoin_pay_is_rounded_to_cents(): void
    {
        $e = Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-11-08']);
        $e->compensations()->create(['amount' => '1000', 'currency_code' => 'USDT', 'effective_from' => '2026-11-08']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();

        // 1000 × 23/30 days = 766.666…
        $line = PayrollRun::query()->sole()->lines()->sole();
        $this->assertSame('766.67', (string) BigDecimal::of($line->base)->strippedOfTrailingZeros());
    }

    public function test_a_draft_payroll_can_be_deleted_unless_it_has_payment_history(): void
    {
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-09'])->assertSessionHasNoErrors();
        $empty = PayrollRun::query()->sole();
        $this->assertSame(0, $empty->lines()->count());
        $this->delete(route('payroll.destroy', $empty))->assertRedirect(route('payroll.index'));
        $this->assertNull($empty->fresh());

        // Approved, paid, reversed and reopened: kept.
        $this->engage($this->jane, '1000');
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11']);
        $run = PayrollRun::query()->sole();
        $this->post(route('payroll.submit', $run));
        $this->post(route('payroll.approve', $run));
        $this->delete(route('payroll.destroy', $run))->assertSessionHasErrors('run');
        $this->post(route('payroll.pay', $run), ['money_account_id' => $this->moneyAccount($this->entity)->id, 'date' => '2026-12-01', 'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '1000']]]);
        $this->post(route('payroll.payments.reverse', $run->payments()->sole()));
        $this->post(route('payroll.reopen', $run))->assertSessionHasNoErrors();
        $this->delete(route('payroll.destroy', $run))->assertSessionHasErrors('run');
        $this->assertNotNull($run->fresh());
    }

    public function test_the_payroll_shows_its_total_in_the_reporting_currency(): void
    {
        $this->rate('USDT', '0.9', '2026-11-27');
        $this->engage($this->jane, '1000');
        $e = Engagement::query()->create(['person_id' => $this->john->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => '2000', 'currency_code' => 'USDT', 'effective_from' => '2026-01-01']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11']);
        $run = PayrollRun::query()->sole();

        // Reporting currency EUR (default): 1000 EUR + 2000 USDT × 0.9.
        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p
            ->where('run.combined.currency', 'EUR')->where('run.combined.net', '2800')->where('run.combined.missing', []));
        $this->get(route('payroll.index'))->assertInertia(fn ($p) => $p->where('runs.data.0.combined.net', '2800'));
    }

    public function test_the_payroll_downloads_as_a_pdf(): void
    {
        $this->rate('USDT', '0.9', '2026-11-27');
        $this->engage($this->jane, '1000');
        $e = Engagement::query()->create(['person_id' => $this->john->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Developer', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => '2000', 'currency_code' => 'USDT', 'effective_from' => '2026-01-01']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11']);
        $run = PayrollRun::query()->sole();
        $this->post(route('payroll.submit', $run));
        $this->post(route('payroll.approve', $run));
        $this->post(route('payroll.pay', $run), ['money_account_id' => $this->moneyAccount($this->entity)->id, 'date' => '2026-11-27', 'items' => [['line_id' => $run->lines()->where('person_id', $this->jane->id)->sole()->id, 'paid' => '1000']]]);

        $response = $this->get(route('payroll.pdf', $run))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
        if ($dir = getenv('PAYROLL_PDF_OUT')) {
            file_put_contents($dir.'/payroll.pdf', (string) $response->getContent());
        }

        $this->actingAs(User::factory()->create())->get(route('payroll.pdf', $run))->assertForbidden();
    }
}
