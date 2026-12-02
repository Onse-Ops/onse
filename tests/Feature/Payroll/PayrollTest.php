<?php

namespace Tests\Feature\Payroll;

use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Tests\Feature\Finance\LedgerTestCase;

class PayrollTest extends LedgerTestCase
{
    private Entity $entity;

    private Person $jane;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity();
        $this->jane = Person::factory()->create(['legal_name' => 'Jane Doe', 'preferred_name' => null]);
    }

    private function engage(Person $person, string $start = '2026-01-01', ?string $end = null, string $type = 'employment'): Engagement
    {
        return Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $this->entity->id, 'type' => $type, 'title' => 'Engineer', 'start_date' => $start, 'end_date' => $end]);
    }

    private function pay(Engagement $e, string $amount, string $from = '2026-01-01', ?string $to = null, string $period = 'monthly', string $currency = 'EUR'): void
    {
        $e->compensations()->create(['amount' => $amount, 'currency_code' => $currency, 'period' => $period, 'effective_from' => $from, 'effective_to' => $to]);
    }

    private function draft(string $month = '2026-11'): PayrollRun
    {
        $this->actingAs($this->owner())->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => $month])->assertSessionHasNoErrors();

        return PayrollRun::query()->latest('id')->firstOrFail();
    }

    private function approve(PayrollRun $run): void
    {
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
    }

    /** Balance (debit − credit) of an account code, optionally for one person. */
    private function balance(string $code, ?Person $person = null): string
    {
        $lines = JournalLine::query()->where('gl_account_id', $this->account($this->entity, $code)->id)
            ->whereHas('entry', fn ($q) => $q->where('status', 'posted'))
            ->when($person, fn ($q) => $q->where('person_id', $person->id))->get();

        return (string) $lines->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit)->minus($l->credit), BigDecimal::zero())->toScale(2);
    }

    public function test_base_pay_is_prorated_from_the_compensation_history(): void
    {
        $this->pay($this->engage($this->jane, '2026-11-16'), '3000');               // 15 of 30 days
        $bob = Person::factory()->create();
        $this->pay($this->engage($bob), '60000', period: 'annual');                  // full month of a yearly salary
        $raise = Person::factory()->create();
        $e = $this->engage($raise);
        $this->pay($e, '3000', '2026-01-01', '2026-11-10');                          // 10 days at 3000
        $this->pay($e, '4000', '2026-11-11');                                        // 20 days at 4000
        $hourly = Person::factory()->create();
        $this->pay($this->engage($hourly, type: 'contractor'), '50', period: 'hourly');
        $gone = Person::factory()->create();
        $this->pay($this->engage($gone, '2025-01-01', '2026-10-31'), '9999');       // ended before November

        $run = $this->draft();
        $base = fn (Person $p) => (string) BigDecimal::of($run->lines()->where('person_id', $p->id)->sole()->base)->toScale(2);

        $this->assertSame('1500.00', $base($this->jane));
        $this->assertSame('5000.00', $base($bob));
        $this->assertSame('3666.67', $base($raise));
        $this->assertSame('0.00', $base($hourly));
        $this->assertStringContainsString('enter the amount', (string) $run->lines()->where('person_id', $hourly->id)->sole()->calculation);
        $this->assertSame('contractor', $run->lines()->where('person_id', $hourly->id)->sole()->kind);
        $this->assertFalse($run->lines()->where('person_id', $gone->id)->exists());

        // One run per entity and month.
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasErrors('period');
    }

    public function test_split_pay_in_two_currencies_gives_one_line_per_currency(): void
    {
        $engagement = $this->engage($this->jane, '2026-10-01');
        $this->actingAs($this->owner());
        $store = fn (string $amount, string $currency) => $this->post(route('compensations.store', $engagement), [
            'amount' => $amount, 'currency_code' => $currency, 'period' => 'monthly', 'is_gross' => true,
            'payout_method' => $currency === 'USDT' ? 'crypto' : 'bank', 'effective_from' => '2026-10-01',
        ]);

        $store('2000', 'USDT')->assertSessionHasNoErrors();
        $store('300000', 'RUB')->assertSessionHasNoErrors();      // the other part of the same pay
        $store('2500', 'USDT')->assertSessionHasErrors('effective_from'); // same currency still may not overlap

        $run = $this->draft('2026-10');
        $lines = $run->lines()->orderBy('currency_code')->get();
        $this->assertSame(['RUB', 'USDT'], $lines->pluck('currency_code')->all());
        $this->assertSame(['300000', '2000'], $lines->map(fn (PayrollLine $l) => (string) BigDecimal::of($l->base)->strippedOfTrailingZeros())->all());
        $this->assertSame(['bank', 'crypto'], $lines->pluck('payout_method')->all());
    }

    public function test_approval_posts_the_accrual_and_locks_the_run(): void
    {
        $this->pay($this->engage($this->jane), '4000');
        $run = $this->draft();
        $line = $run->lines()->sole();

        $this->put(route('payroll.lines.update', $line), ['bonus' => '500', 'deduction' => '900', 'employer_tax' => '950', 'note' => 'Q4 bonus'])->assertSessionHasNoErrors();
        $this->put(route('payroll.lines.update', $line), ['deduction' => '99999'])->assertSessionHasErrors('deduction');
        $this->approve($run);
        $run->refresh();

        $this->assertSame('approved', $run->status->value);
        $this->assertSame('2026-11-30', $run->accrualEntry->date->toDateString());
        $this->assertSame('4500.00', $this->balance('6100'));
        $this->assertSame('950.00', $this->balance('6200'));
        $this->assertSame('-3600.00', $this->balance('2200', $this->jane));
        $this->assertSame('-1850.00', $this->balance('2300'));

        // Locked after approval; payroll entries cannot be reversed from the journal.
        $this->put(route('payroll.lines.update', $line), ['bonus' => '1'])->assertSessionHasErrors('run');
        $this->post(route('finance.transactions.reverse', $run->accrualEntry), ['reason' => 'Test'])->assertSessionHasErrors('entry');

        // Reopening reverses the accrual.
        $this->post(route('payroll.reopen', $run))->assertSessionHasNoErrors();
        $this->assertSame('draft', $run->fresh()->status->value);
        $this->assertSame('0.00', $this->balance('6100'));
        $this->assertSame('0.00', $this->balance('2200'));
    }

    public function test_partial_and_batch_payments_clear_the_payable(): void
    {
        $this->pay($this->engage($this->jane), '1000');
        $bob = Person::factory()->create();
        $this->pay($this->engage($bob), '2000');
        $run = $this->draft();
        $this->approve($run);
        $bank = $this->moneyAccount($this->entity);
        [$janeLine, $bobLine] = [$run->lines()->where('person_id', $this->jane->id)->sole(), $run->lines()->where('person_id', $bob->id)->sole()];

        $this->post(route('payroll.pay', $run), ['money_account_id' => $bank->id, 'date' => '2026-12-01', 'items' => [['line_id' => $janeLine->id, 'paid' => '400']]])->assertSessionHasNoErrors();
        $this->assertSame('approved', $run->fresh()->status->value);
        // Overpaying is refused.
        $this->post(route('payroll.pay', $run), ['money_account_id' => $bank->id, 'date' => '2026-12-01', 'items' => [['line_id' => $janeLine->id, 'paid' => '601']]])->assertSessionHasErrors('items.0.paid');

        $this->post(route('payroll.pay', $run), ['money_account_id' => $bank->id, 'date' => '2026-12-02', 'items' => [
            ['line_id' => $janeLine->id, 'paid' => '600'], ['line_id' => $bobLine->id, 'paid' => '2000'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame('paid', $run->fresh()->status->value);
        $this->assertSame('0.00', $this->balance('2200'));
        $this->assertSame('-3000.00', $this->balance($bank->glAccount->code));

        // Undoing a payment reopens the run.
        $payment = $run->payments()->latest('id')->first();
        $this->post(route('payroll.payments.reverse', $payment))->assertSessionHasNoErrors();
        $this->assertSame('approved', $run->fresh()->status->value);
        $this->assertSame('-2600.00', $this->balance('2200'));
        $this->post(route('payroll.reopen', $run))->assertSessionHasErrors('run'); // a payment remains
    }

    public function test_crypto_payout_with_fx_difference_is_matched_to_the_chain_transfer(): void
    {
        $this->jane->forceFill(['payout_details' => ['crypto_address' => 'TJaneAddress000000000000000000000']])->save();
        $this->pay($this->engage($this->jane), '1000');
        $run = $this->draft();
        $this->approve($run);
        $usdt = $this->moneyAccount($this->entity, 'USDT', MoneyAccountType::CryptoWallet, 'Treasury');
        $wallet = Wallet::query()->create(['entity_id' => $this->entity->id, 'chain' => 'tron', 'address' => 'TTreasury00000000000000000000000', 'label' => 'Treasury', 'custodian' => 'self', 'sync_from' => '2026-01-01']);
        $token = WalletToken::query()->create(['wallet_id' => $wallet->id, 'token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $usdt->id]);
        $tx = WalletTransaction::query()->create(['wallet_id' => $wallet->id, 'wallet_token_id' => $token->id, 'tx_hash' => 'abc', 'log_index' => 0, 'occurred_at' => '2026-11-28 10:00:00', 'direction' => 'out', 'from_address' => $wallet->address, 'to_address' => 'TJaneAddress000000000000000000000', 'amount' => '1100', 'currency_code' => 'USDT']);
        $line = $run->lines()->sole();

        $this->getJson(route('payroll.candidates', [$run, 'money_account_id' => $usdt->id]))->assertOk()->assertJsonPath('0.id', $tx->id)->assertJsonPath('0.knownPayee', true)->assertJsonPath('0.day', '2026-11-28');

        // 1 100 USDT at 0.90 EUR = 990 EUR clears a 1 000 EUR payable: 10 EUR FX gain.
        $this->post(route('payroll.pay', $run), [
            'money_account_id' => $usdt->id, 'date' => '2026-12-01', 'rate' => '0.9', 'wallet_transaction_id' => $tx->id,
            'items' => [['line_id' => $line->id, 'paid' => '1100', 'settled' => '1000']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('paid', $run->fresh()->status->value);
        $this->assertSame('0.00', $this->balance('2200'));
        $this->assertSame('-10.00', $this->balance('7100'));
        $this->assertSame('categorised', $tx->fresh()->status);
        $this->assertSame($run->payments()->sole()->journal_entry_id, $tx->fresh()->journal_entry_id);
        // Booked on the day the transfer happened, not the day it was entered.
        $this->assertSame('2026-11-28', $run->payments()->sole()->journalEntry->date->toDateString());
        $this->get(route('finance.transactions.show', $tx->fresh()->journal_entry_id))
            ->assertInertia(fn ($p) => $p->where('onchain.transfers.0.id', $tx->id)->where('onchain.unmatched', []));

        // Reversing the payment sends the transfer back to the inbox.
        $this->post(route('payroll.payments.reverse', $run->payments()->sole()))->assertSessionHasNoErrors();
        $this->assertSame('pending', $tx->fresh()->status);
    }

    public function test_permissions_and_payslips(): void
    {
        $user = User::factory()->create();
        $this->jane->forceFill(['user_id' => $user->id])->save();
        $this->pay($this->engage($this->jane), '1000');
        $run = $this->draft();
        $line = $run->lines()->sole();
        $hr = $this->userWithRole(SystemRole::Hr);          // no payroll: it shows salaries
        $finance = $this->userWithRole(SystemRole::Finance); // view + prepare + pay
        $outsider = $this->userWithRole(SystemRole::Manager, Entity::factory()->create());

        $this->actingAs($outsider)->get(route('payroll.show', $run))->assertForbidden();
        $this->actingAs($hr)->get(route('payroll.show', $run))->assertForbidden();
        $this->actingAs($finance)->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->actingAs($finance)->post(route('payroll.approve', $run))->assertForbidden();

        // No payslip before approval, then only for the person and payroll viewers.
        $this->actingAs($user)->get(route('payroll.lines.payslip', $line))->assertNotFound();
        $this->actingAs($this->owner())->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
        $this->actingAs($user)->get(route('payroll.lines.payslip', $line))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($outsider)->get(route('payroll.lines.payslip', $line))->assertForbidden();
        $this->actingAs($user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('payslips.0.id', $line->id)->where('payslips.0.net', '1000'));
    }

    public function test_regenerate_keeps_manual_changes(): void
    {
        $e = $this->engage($this->jane);
        $this->pay($e, '1000');
        $run = $this->draft();
        $line = $run->lines()->sole();
        $this->put(route('payroll.lines.update', $line), ['base' => '1200', 'bonus' => '50'])->assertSessionHasNoErrors();

        $e->compensations()->update(['amount' => '1100']);
        $this->post(route('payroll.regenerate', $run))->assertSessionHasNoErrors();

        $line->refresh();
        $this->assertSame('1100', (string) BigDecimal::of($line->computed_base)->strippedOfTrailingZeros());
        $this->assertSame('1200', (string) BigDecimal::of($line->base)->strippedOfTrailingZeros());
        $this->assertTrue($line->base_overridden);
    }

    public function test_monthly_command_drafts_missing_runs(): void
    {
        $this->pay($this->engage($this->jane), '1000');
        Entity::factory()->create(); // nobody engaged: skipped

        $this->artisan('payroll:draft', ['--month' => '2026-11'])->assertSuccessful();
        $this->artisan('payroll:draft', ['--month' => '2026-11'])->assertSuccessful();

        $this->assertSame(1, PayrollRun::query()->count());
        $this->assertSame(1, PayrollLine::query()->count());
    }

    public function test_money_accounts_of_other_entities_are_refused(): void
    {
        $this->pay($this->engage($this->jane), '1000');
        $run = $this->draft();
        $this->approve($run);
        $foreign = $this->moneyAccount($this->entity('OTHER'));

        $this->post(route('payroll.pay', $run), ['money_account_id' => $foreign->id, 'date' => '2026-12-01', 'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '1000']]])
            ->assertSessionHasErrors('money_account_id');
        $this->assertSame(0, MoneyAccount::query()->where('entity_id', $this->entity->id)->count());
    }
}
