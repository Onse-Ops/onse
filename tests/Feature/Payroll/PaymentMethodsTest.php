<?php

namespace Tests\Feature\Payroll;

use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletToken;
use Tests\Feature\Finance\LedgerTestCase;

/** A company pays with the bank accounts (by currency) and wallets (by network) chosen for payroll. */
class PaymentMethodsTest extends LedgerTestCase
{
    private const TRON_ADDRESS = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    private Entity $entity;

    private Person $anna;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity();
        $this->user = $this->userWithRole(SystemRole::Employee);
        $this->anna = Person::factory()->create(['legal_name' => 'Anna Koval', 'user_id' => $this->user->id]);
        $this->moneyAccount($this->entity, 'EUR', MoneyAccountType::Bank, 'Main EUR')->update(['pays_payroll' => true]);
    }

    private function tronWallet(Entity $entity): Wallet
    {
        $usdt = $this->moneyAccount($entity, 'USDT', MoneyAccountType::CryptoWallet, 'Treasury');
        $wallet = Wallet::query()->create(['entity_id' => $entity->id, 'chain' => 'tron', 'address' => 'TTreasury00000000000000000000000', 'label' => 'T', 'custodian' => 'self', 'sync_from' => '2026-01-01', 'pays_payroll' => true]);
        WalletToken::query()->create(['wallet_id' => $wallet->id, 'token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $usdt->id]);

        return $wallet;
    }

    private function engage(): Engagement
    {
        return Engagement::query()->create(['person_id' => $this->anna->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
    }

    public function test_the_entity_page_shows_what_it_pays_with(): void
    {
        $this->tronWallet($this->entity);
        $this->moneyAccount($this->entity, 'EUR', MoneyAccountType::Card, 'Card');   // cards don't pay people

        $this->actingAs($this->owner())->get(route('holding.entities.show', $this->entity))->assertInertia(fn ($p) => $p
            ->where('paysWith.banks', [['name' => 'Main EUR', 'institution' => null, 'currency' => 'EUR', 'default' => false]])
            ->where('paysWith.networks', [['key' => 'tron', 'name' => 'TRON', 'tokens' => ['USDT'], 'defaultWallet' => null]]));
    }

    public function test_the_portal_offers_only_what_the_employers_can_pay_with(): void
    {
        // Not engaged yet: nothing narrows it down.
        $this->actingAs($this->user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('payoutOptions', ['networks' => ['tron', 'ethereum'], 'bank' => true]));

        $this->engage();
        $this->actingAs($this->user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('payoutOptions', ['networks' => [], 'bank' => true]));
        $this->actingAs($this->user)->put(route('portal.payout'), ['crypto_address' => self::TRON_ADDRESS, 'crypto_network' => 'tron'])->assertSessionHasErrors('crypto_network');

        $wallet = $this->tronWallet($this->entity);
        $this->actingAs($this->user)->get(route('portal.profile', ['step' => 'payout']))->assertInertia(fn ($p) => $p->where('payoutOptions', ['networks' => ['tron'], 'bank' => true]));
        $this->actingAs($this->user)->put(route('portal.payout'), ['crypto_address' => self::TRON_ADDRESS, 'crypto_network' => 'tron'])->assertSessionHasNoErrors();

        // The wallet is retired: a bank-only change keeps the address on file.
        $wallet->update(['is_active' => false]);
        $this->actingAs($this->user)->put(route('portal.payout'), ['iban' => 'PT50 0002 0123 1234 5678 9015 4', 'bank_name' => 'CGD'])->assertSessionHasNoErrors();
        $pending = $this->anna->fresh()->payout_pending;
        $this->assertSame(self::TRON_ADDRESS, $pending['crypto_address']);
        $this->assertSame('PT50 0002 0123 1234 5678 9015 4', $pending['iban']);
    }

    public function test_payroll_flags_a_line_the_company_cannot_pay(): void
    {
        $engagement = $this->engage();
        $engagement->compensations()->create(['amount' => '2000', 'currency_code' => 'USDT', 'payout_method' => 'crypto', 'effective_from' => '2026-01-01']);
        $this->anna->forceFill(['payout_details' => ['crypto_address' => self::TRON_ADDRESS, 'crypto_network' => 'tron']])->save();
        $this->actingAs($this->owner());
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();

        $problem = fn () => $this->get(route('payroll.show', $run))->assertOk()->inertiaProps('run.lines.0.payoutProblem');
        $this->assertSame('The company has no TRON wallet chosen for payroll to pay to this address.', $problem());

        $this->tronWallet($this->entity);
        $this->assertNull($problem());

        $this->anna->forceFill(['payout_details' => ['crypto_address' => self::TRON_ADDRESS, 'crypto_network' => null]])->save();
        $this->assertSame('The crypto address has no network.', $problem());
    }

    public function test_only_the_accounts_and_wallets_chosen_for_payroll_pay_people(): void
    {
        $wallet = $this->tronWallet($this->entity);
        $old = $this->moneyAccount($this->entity, 'USD', MoneyAccountType::Bank, '[Old] Card');
        $main = MoneyAccount::query()->where('name', 'Main EUR')->sole();
        $this->engage();
        $owner = $this->owner();

        // Not ticked: listed to choose from, but not paying.
        $this->actingAs($owner)->get(route('holding.entities.show', $this->entity))->assertInertia(fn ($p) => $p
            ->where('paysWith.banks', [['name' => 'Main EUR', 'institution' => null, 'currency' => 'EUR', 'default' => false]])
            ->where('paysWithChoices.accounts', [
                ['id' => $main->id, 'name' => 'Main EUR', 'institution' => null, 'currency' => 'EUR', 'selected' => true, 'default' => false],
                ['id' => $old->id, 'name' => '[Old] Card', 'institution' => null, 'currency' => 'USD', 'selected' => false, 'default' => false],
            ])
            ->where('paysWithChoices.wallets', [['id' => $wallet->id, 'label' => 'T', 'chain' => 'tron', 'network' => 'TRON', 'tokens' => ['USDT'], 'selected' => true, 'default' => false]]));

        // Untick the bank and the wallet, tick the USD account.
        $this->actingAs($owner)->put(route('holding.entities.pays-with.update', $this->entity), ['accounts' => [$old->id], 'wallets' => []])->assertSessionHasNoErrors();
        $this->assertFalse($main->fresh()->pays_payroll);
        $this->assertTrue($old->fresh()->pays_payroll);
        $this->assertFalse($wallet->fresh()->pays_payroll);
        $this->actingAs($this->user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('payoutOptions', ['networks' => [], 'bank' => true]));

        // Nothing ticked: no payout options at all.
        $this->actingAs($owner)->put(route('holding.entities.pays-with.update', $this->entity), ['accounts' => [], 'wallets' => []])->assertSessionHasNoErrors();
        $this->actingAs($this->user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('payoutOptions', ['networks' => [], 'bank' => false]));
    }

    public function test_choosing_is_limited_to_the_entitys_own_accounts_and_to_finance_posters(): void
    {
        $other = $this->entity('OTHR');
        $foreign = $this->moneyAccount($other, 'EUR', MoneyAccountType::Bank, 'Elsewhere');

        $this->actingAs($this->owner())->put(route('holding.entities.pays-with.update', $this->entity), ['accounts' => [$foreign->id], 'wallets' => []])
            ->assertSessionHasErrors('accounts.0');
        $this->assertFalse((bool) $foreign->fresh()->pays_payroll);

        $viewer = $this->userWithRole(SystemRole::Auditor);
        $this->actingAs($viewer)->put(route('holding.entities.pays-with.update', $this->entity), ['accounts' => [], 'wallets' => []])->assertForbidden();
        $this->actingAs($viewer)->get(route('holding.entities.show', $this->entity))->assertInertia(fn ($p) => $p->where('paysWithChoices', null));
    }
}
