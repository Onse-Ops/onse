<?php

namespace Tests\Feature\Payroll;

use App\Enums\MoneyAccountType;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\Wallet;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Tests\Feature\Finance\LedgerTestCase;

/** Paying EUR salaries from a USDT wallet: the plan converts, the payment settles what was sent. */
class PayoutPlanTest extends LedgerTestCase
{
    private const JANE = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    private Entity $entity;

    private MoneyAccount $usdt;

    private MoneyAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity();
        $this->actingAs($this->owner());
        // 1 USDT = 0.925 EUR, so 1 EUR ≈ 1.081081 USDT (the plan quotes today's).
        $this->rate('USDT', '0.925', '2026-11-27');
        $this->rate('USDT', '0.925', now()->toDateString());
        $this->bank = $this->moneyAccount($this->entity, 'EUR');
        $this->bank->update(['pays_payroll' => true]);
        $this->usdt = $this->moneyAccount($this->entity, 'USDT', MoneyAccountType::CryptoWallet, 'Treasury');
        $wallet = Wallet::query()->create(['entity_id' => $this->entity->id, 'chain' => 'tron', 'address' => 'TTreasury00000000000000000000000', 'label' => 'T', 'custodian' => 'self', 'sync_from' => '2026-01-01', 'pays_payroll' => true]);
        WalletToken::query()->create(['wallet_id' => $wallet->id, 'token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $this->usdt->id]);
    }

    private function approvedRun(Person $person): PayrollRun
    {
        $e = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01', 'payout_method' => 'crypto']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->latest('id')->firstOrFail();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();

        return $run;
    }

    private function jane(): Person
    {
        $jane = Person::factory()->create();
        $jane->forceFill(['payout_details' => ['crypto_address' => self::JANE, 'crypto_network' => 'tron']])->save();

        return $jane;
    }

    public function test_the_plan_suggests_the_wallet_on_their_network_with_todays_rate(): void
    {
        $run = $this->approvedRun($this->jane());

        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p
            ->where('run.lines.0.payFromAccountId', $this->usdt->id)
            ->where('payQuotes.EUR>USDT', fn ($r) => str_starts_with((string) $r, '1.081081'))
            ->where('moneyAccounts', fn ($list) => collect($list)->firstWhere('id', $this->usdt->id)['network'] === 'tron'
                && collect($list)->firstWhere('id', $this->usdt->id)['sendDecimals'] === 2));
    }

    public function test_coins_are_paid_person_by_person_even_from_a_provider_account(): void
    {
        $provider = $this->moneyAccount($this->entity, 'USDT', MoneyAccountType::PaymentProvider, 'Provider');
        $run = $this->approvedRun($this->jane());

        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p->where('moneyAccounts', fn ($list) => collect($list)->firstWhere('id', $provider->id)['perPerson'] === true
            && collect($list)->firstWhere('id', $this->usdt->id)['perPerson'] === true
            && collect($list)->firstWhere('id', $this->bank->id)['perPerson'] === false));
    }

    public function test_the_default_account_is_suggested_over_older_ones(): void
    {
        // A second TRON wallet, set as the default for the network.
        $new = $this->moneyAccount($this->entity, 'USDT', MoneyAccountType::CryptoWallet, 'Z treasury');
        $wallet = Wallet::query()->create(['entity_id' => $this->entity->id, 'chain' => 'tron', 'address' => 'TNew0000000000000000000000000000', 'label' => 'New', 'custodian' => 'self', 'sync_from' => '2026-01-01', 'pays_payroll' => true]);
        WalletToken::query()->create(['wallet_id' => $wallet->id, 'token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $new->id]);
        $old = Wallet::query()->where('label', 'T')->sole();

        // One default per network.
        $this->put(route('holding.entities.pays-with.update', $this->entity), ['accounts' => [$this->bank->id], 'wallets' => [$old->id, $wallet->id], 'default_wallets' => [$old->id, $wallet->id]])
            ->assertSessionHasErrors('default_wallets');
        // A default must be ticked.
        $this->put(route('holding.entities.pays-with.update', $this->entity), ['accounts' => [], 'wallets' => [$old->id, $wallet->id], 'default_accounts' => [$this->bank->id]])
            ->assertSessionHasErrors('default_accounts');
        $this->put(route('holding.entities.pays-with.update', $this->entity), ['accounts' => [$this->bank->id], 'wallets' => [$old->id, $wallet->id], 'default_wallets' => [$wallet->id]])
            ->assertSessionHasNoErrors();
        $this->assertTrue($wallet->fresh()->payroll_default);

        $run = $this->approvedRun($this->jane());
        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p->where('run.lines.0.payFromAccountId', $new->id));
    }

    public function test_the_planned_account_is_kept_and_must_be_the_companys(): void
    {
        $run = $this->approvedRun($this->jane());
        $line = $run->lines()->sole();
        $elsewhere = $this->moneyAccount($this->entity('OTHER'), 'EUR');

        $this->put(route('payroll.lines.pay-from', $line), ['money_account_id' => $elsewhere->id])->assertSessionHasErrors('money_account_id');
        $this->put(route('payroll.lines.pay-from', $line), ['money_account_id' => $this->bank->id])->assertSessionHasNoErrors();
        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p->where('run.lines.0.payFromAccountId', $this->bank->id));
    }

    public function test_sending_the_euro_figure_in_usdt_leaves_the_rest_owed(): void
    {
        $run = $this->approvedRun($this->jane());
        $line = $run->lines()->sole();
        $token = WalletToken::query()->where('money_account_id', $this->usdt->id)->sole();
        $tx = WalletTransaction::query()->create(['wallet_id' => $token->wallet_id, 'wallet_token_id' => $token->id, 'tx_hash' => 'h', 'log_index' => 0, 'occurred_at' => '2026-11-27 10:00:00', 'direction' => 'out', 'from_address' => 'TTreasury00000000000000000000000', 'to_address' => self::JANE, 'amount' => '1000', 'currency_code' => 'USDT']);

        // 1000 USDT is worth 925 EUR: that is what it settles (the form fills this in).
        $this->post(route('payroll.pay', $run), ['money_account_id' => $this->usdt->id, 'date' => '2026-11-27', 'wallet_transaction_id' => $tx->id, 'items' => [['line_id' => $line->id, 'paid' => '1000', 'settled' => '925']]])
            ->assertSessionHasNoErrors();

        $this->assertSame('approved', $run->fresh()->status->value);
        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p->where('run.lines.0.remaining', '75'));
    }
}
