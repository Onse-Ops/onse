<?php

namespace Tests\Feature\Payroll;

use App\Enums\MoneyAccountType;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\JournalLine;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the Phase 5 review. */
class PayrollReviewRegressionTest extends LedgerTestCase
{
    private Entity $entity;

    private Person $jane;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity();
        $this->jane = Person::factory()->create();
        $this->actingAs($this->owner());
    }

    private function draftRun(string $amount = '1000', string $currency = 'EUR', string $type = 'employment', string $month = '2026-11'): PayrollRun
    {
        $e = Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => $type, 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => $amount, 'currency_code' => $currency, 'effective_from' => '2026-01-01']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => $month])->assertSessionHasNoErrors();

        return PayrollRun::query()->latest('id')->firstOrFail();
    }

    private function approve(PayrollRun $run): void
    {
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();
    }

    private function payable(?Person $person = null): string
    {
        $lines = JournalLine::query()->where('gl_account_id', $this->account($this->entity, '2200')->id)
            ->when($person, fn ($q) => $q->where('person_id', $person->id))->get();

        return (string) $lines->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit)->minus($l->credit), BigDecimal::zero())->toScale(2);
    }

    public function test_reversals_keep_the_person_sub_ledger(): void
    {
        $run = $this->draftRun();
        $this->approve($run);
        $bank = $this->moneyAccount($this->entity);
        $this->post(route('payroll.pay', $run), ['money_account_id' => $bank->id, 'date' => '2026-12-01', 'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '1000']]]);
        $this->post(route('payroll.payments.reverse', $run->payments()->sole()))->assertSessionHasNoErrors();
        $this->assertSame('-1000.00', $this->payable($this->jane));

        $this->post(route('payroll.reopen', $run))->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->payable($this->jane));
    }

    public function test_lines_with_payment_history_are_kept(): void
    {
        $run = $this->draftRun();
        $this->approve($run);
        $bank = $this->moneyAccount($this->entity);
        $line = $run->lines()->sole();
        $this->post(route('payroll.pay', $run), ['money_account_id' => $bank->id, 'date' => '2026-12-01', 'items' => [['line_id' => $line->id, 'paid' => '400']]]);
        $this->post(route('payroll.payments.reverse', $run->payments()->sole()));
        $this->post(route('payroll.reopen', $run))->assertSessionHasNoErrors();

        $this->delete(route('payroll.lines.destroy', $line))->assertSessionHasErrors('run');
        $this->post(route('payroll.regenerate', $run))->assertSessionHasNoErrors();
        $this->assertNotNull($line->fresh());
    }

    public function test_rounded_partial_payments_still_close_the_line(): void
    {
        $this->rate('USD', '0.3', '2026-11-27');
        $run = $this->draftRun('1000', 'USD');
        $this->approve($run);
        $usd = $this->moneyAccount($this->entity, 'USD');
        $line = $run->lines()->sole();

        $this->post(route('payroll.pay', $run), ['money_account_id' => $usd->id, 'date' => '2026-11-27', 'items' => [['line_id' => $line->id, 'paid' => '999.99']]])->assertSessionHasNoErrors();
        $this->post(route('payroll.pay', $run), ['money_account_id' => $usd->id, 'date' => '2026-11-27', 'items' => [['line_id' => $line->id, 'paid' => '0.01']]])->assertSessionHasNoErrors();

        $this->assertSame('paid', $run->fresh()->status->value);
        $this->assertSame('0.00', $this->payable());
    }

    public function test_foreign_pay_can_be_approved_before_month_end(): void
    {
        // Today is 2026-11-27; the period ends on the 30th, and only today's rate exists.
        $this->rate('USD', '0.9', '2026-11-27');
        $run = $this->draftRun('1000', 'USD');

        $this->approve($run);

        $this->assertSame('approved', $run->fresh()->status->value);
    }

    public function test_crypto_match_needs_the_same_amount_and_stays_with_payroll(): void
    {
        $run = $this->draftRun();
        $this->approve($run);
        $usdt = $this->moneyAccount($this->entity, 'USDT', MoneyAccountType::CryptoWallet, 'Treasury');
        $wallet = Wallet::query()->create(['entity_id' => $this->entity->id, 'chain' => 'tron', 'address' => 'TTreasury00000000000000000000000', 'label' => 'T', 'custodian' => 'self', 'sync_from' => '2026-01-01']);
        $token = WalletToken::query()->create(['wallet_id' => $wallet->id, 'token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $usdt->id]);
        $tx = WalletTransaction::query()->create(['wallet_id' => $wallet->id, 'wallet_token_id' => $token->id, 'tx_hash' => 'h', 'log_index' => 0, 'occurred_at' => '2026-12-01 10:00:00', 'direction' => 'out', 'from_address' => $wallet->address, 'to_address' => 'TX', 'amount' => '5', 'currency_code' => 'USDT']);
        // No approved address here: paid elsewhere on purpose.
        $base = ['money_account_id' => $usdt->id, 'date' => '2026-12-01', 'rate' => '0.9', 'wallet_transaction_id' => $tx->id, 'other_address' => true];
        $line = $run->lines()->sole();

        $this->post(route('payroll.pay', $run), [...$base, 'items' => [['line_id' => $line->id, 'paid' => '1100', 'settled' => '1000']]])->assertSessionHasErrors('wallet_transaction_id');

        $tx->update(['amount' => '1100']);
        $this->post(route('payroll.pay', $run), [...$base, 'items' => [['line_id' => $line->id, 'paid' => '1100', 'settled' => '1000']]])->assertSessionHasNoErrors();

        // The inbox cannot unlink it behind the payroll's back.
        $this->post(route('finance.wallets.inbox.reopen', $tx))->assertSessionHasErrors();
        $this->assertSame('categorised', $tx->fresh()->status);
    }

    public function test_invoices_are_fixed_once_paid(): void
    {
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        $user = User::factory()->create();
        $this->jane->forceFill(['user_id' => $user->id])->save();
        $run = $this->draftRun(type: 'contractor');
        $line = $run->lines()->sole();
        $this->actingAs($user)->post(route('payroll.lines.invoice.store', $line), ['invoice' => UploadedFile::fake()->create('inv.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $first = $line->fresh()->invoice_path;

        $this->actingAs($this->owner());
        $this->approve($run);
        $this->post(route('payroll.pay', $run), ['money_account_id' => $this->moneyAccount($this->entity)->id, 'date' => '2026-12-01', 'items' => [['line_id' => $line->id, 'paid' => '1000']]]);

        $this->actingAs($user)->post(route('payroll.lines.invoice.store', $line), ['invoice' => UploadedFile::fake()->create('other.pdf', 10, 'application/pdf')])->assertSessionHasErrors('invoice');
        $this->assertSame($first, $line->fresh()->invoice_path);
        Storage::disk('local')->assertExists($first);
    }

    public function test_a_run_with_only_employer_taxes_is_paid_on_approval(): void
    {
        $run = $this->draftRun();
        $line = $run->lines()->sole();
        $this->put(route('payroll.lines.update', $line), ['base' => '0', 'employer_tax' => '300'])->assertSessionHasNoErrors();

        $this->approve($run);

        $this->assertSame('paid', $run->fresh()->status->value);
    }
}
