<?php

namespace Tests\Feature\Payroll;

use App\Enums\MoneyAccountType;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\Wallet;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Tests\Feature\Finance\LedgerTestCase;

/** A payout sent too much: the extra is owed back by the person until refunded. */
class PayrollOverpaymentTest extends LedgerTestCase
{
    private Entity $entity;

    private Person $jane;

    private MoneyAccount $usdt;

    private WalletToken $token;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity();
        $this->jane = Person::factory()->create();
        // Transfers below go to her approved address.
        $this->jane->forceFill(['payout_details' => ['crypto_address' => 'TJane', 'crypto_network' => 'tron']])->save();
        $this->actingAs($this->owner());
        $this->rate('USDT', '0.9', '2026-11-27');
        $this->usdt = $this->moneyAccount($this->entity, 'USDT', MoneyAccountType::CryptoWallet, 'Treasury');
        $wallet = Wallet::query()->create(['entity_id' => $this->entity->id, 'chain' => 'tron', 'address' => 'TTreasury00000000000000000000000', 'label' => 'T', 'custodian' => 'self', 'sync_from' => '2026-01-01']);
        $this->token = WalletToken::query()->create(['wallet_id' => $wallet->id, 'token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $this->usdt->id]);
    }

    private function approvedRun(): PayrollRun
    {
        $e = Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => '2000', 'currency_code' => 'USDT', 'effective_from' => '2026-01-01']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->latest('id')->firstOrFail();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();

        return $run;
    }

    private function transfer(string $direction, string $amount): WalletTransaction
    {
        return WalletTransaction::query()->create(['wallet_id' => $this->token->wallet_id, 'wallet_token_id' => $this->token->id, 'tx_hash' => 'h'.(++$this->n), 'log_index' => 0, 'occurred_at' => '2026-11-27 10:00:00', 'direction' => $direction,
            'from_address' => $direction === 'out' ? 'TTreasury00000000000000000000000' : 'TJane', 'to_address' => $direction === 'out' ? 'TJane' : 'TTreasury00000000000000000000000', 'amount' => $amount, 'currency_code' => 'USDT']);
    }

    private function balance(string $code, ?Person $person = null): string
    {
        $lines = JournalLine::query()->where('gl_account_id', $this->account($this->entity, $code)->id)
            ->when($person, fn ($q) => $q->where('person_id', $person->id))->get();

        return (string) $lines->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit)->minus($l->credit), BigDecimal::zero())->toScale(2);
    }

    public function test_an_overpaid_transfer_is_owed_back_until_refunded(): void
    {
        $run = $this->approvedRun();
        $line = $run->lines()->sole();
        $out = $this->transfer('out', '4000');
        $pay = ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'wallet_transaction_id' => $out->id, 'items' => [['line_id' => $line->id, 'paid' => '2000']]];

        // Without saying so, a bigger transfer is still refused.
        $this->post(route('payroll.pay', $run), $pay)->assertSessionHasErrors('wallet_transaction_id');

        $this->post(route('payroll.pay', $run), [...$pay, 'owed_back' => true])->assertSessionHasNoErrors();
        $payment = PayrollPayment::query()->sole();
        $this->assertSame('paid', $run->fresh()->status->value);
        $this->assertSame('categorised', $out->fresh()->status);
        $this->assertSame('2000', (string) $payment->owedBack()->strippedOfTrailingZeros());
        $this->assertSame('1800.00', $this->balance('1350', $this->jane), 'owed back, at 0.9');
        $this->assertSame('0.00', $this->balance('2200'));

        // The run stays payable for the refund; a refund cannot exceed what is owed.
        $refund = ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27'];
        $this->post(route('payroll.payments.refund', $payment), [...$refund, 'amount' => '2500'])->assertSessionHasErrors('amount');
        $back = $this->transfer('in', '2000');
        $this->post(route('payroll.payments.refund', $payment), [...$refund, 'wallet_transaction_id' => $back->id])->assertSessionHasNoErrors();

        $this->assertSame('0.00', $this->balance('1350', $this->jane));
        $this->assertSame('categorised', $back->fresh()->status);
        $this->assertTrue($payment->fresh()->owedBack()->isZero());
        // The inbox cannot unlink it, and the payment cannot be reversed under the refund.
        $this->post(route('finance.wallets.inbox.reopen', $back))->assertSessionHasErrors();
        $this->post(route('payroll.payments.reverse', $payment))->assertSessionHasErrors('payment');

        // Undo both, in order: everything back as it was.
        $this->post(route('payroll.refunds.reverse', $payment->refunds()->sole()))->assertSessionHasNoErrors();
        $this->assertSame('pending', $back->fresh()->status);
        $this->assertSame('1800.00', $this->balance('1350', $this->jane));
        $this->post(route('payroll.payments.reverse', $payment))->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->balance('1350'));
        $this->assertSame('pending', $out->fresh()->status);
    }

    public function test_a_refund_at_another_rate_books_the_difference_and_partial_refunds_add_up(): void
    {
        $run = $this->approvedRun();
        $out = $this->transfer('out', '2300');
        $this->post(route('payroll.pay', $run), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'wallet_transaction_id' => $out->id, 'owed_back' => true,
            'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '2000']]])->assertSessionHasNoErrors();
        $payment = PayrollPayment::query()->sole();

        $this->post(route('payroll.payments.refund', $payment), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'amount' => '100', 'rate' => '1'])->assertSessionHasNoErrors();
        $this->post(route('payroll.payments.refund', $payment), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'amount' => '200'])->assertSessionHasNoErrors();

        $this->assertSame('0.00', $this->balance('1350', $this->jane));
        $this->assertSame('-10.00', $this->balance('7100'), 'received 100 EUR for 90 EUR owed: a gain');
        $this->post(route('payroll.payments.refund', $payment), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'amount' => '1'])->assertSessionHasErrors('payment');
    }

    public function test_a_refund_transfer_slightly_above_the_debt_books_the_rest_as_other_income(): void
    {
        $run = $this->approvedRun();
        $out = $this->transfer('out', '4000');
        $this->post(route('payroll.pay', $run), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'wallet_transaction_id' => $out->id, 'owed_back' => true,
            'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '2000']]])->assertSessionHasNoErrors();
        $payment = PayrollPayment::query()->sole();

        $back = $this->transfer('in', '2000.970471');
        $this->post(route('payroll.payments.refund', $payment), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'wallet_transaction_id' => $back->id])->assertSessionHasNoErrors();

        $this->assertSame('0.00', $this->balance('1350', $this->jane));
        $this->assertSame('-0.87', $this->balance('4900'), '0.970471 USDT at 0.9');
        $this->assertSame('categorised', $back->fresh()->status);
        $this->assertTrue($payment->fresh()->owedBack()->isZero());
    }

    public function test_the_payroll_shows_how_far_paying_is(): void
    {
        $run = $this->approvedRun();
        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p->where('run.progress', ['paid' => 0, 'total' => 1, 'owedBack' => false]));

        $out = $this->transfer('out', '4000');
        $this->post(route('payroll.pay', $run), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'wallet_transaction_id' => $out->id, 'owed_back' => true,
            'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '2000']]])->assertSessionHasNoErrors();

        $this->get(route('payroll.index'))->assertInertia(fn ($p) => $p->where('runs.data.0.status', 'paid')
            ->where('runs.data.0.progress', ['paid' => 1, 'total' => 1, 'owedBack' => true]));
    }
}
