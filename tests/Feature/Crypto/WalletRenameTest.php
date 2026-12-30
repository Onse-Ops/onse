<?php

namespace Tests\Feature\Crypto;

use App\Enums\SystemRole;
use App\Models\MoneyAccount;
use App\Models\Wallet;
use App\Models\WalletToken;

class WalletRenameTest extends CryptoTestCase
{
    /** @return list<array{string, string}> money account name, GL name */
    private function names(): array
    {
        return MoneyAccount::query()->with('glAccount')->orderBy('currency_code')->get()
            ->map(fn (MoneyAccount $m) => [$m->name, $m->glAccount->name])->all();
    }

    private function asset(Wallet $wallet, string $currency): WalletToken
    {
        return $wallet->tokens()->where('currency_code', $currency)->with('moneyAccount.glAccount')->firstOrFail();
    }

    public function test_renaming_a_wallet_renames_its_accounts_and_their_gl_accounts(): void
    {
        $wallet = $this->wallet($this->entity(), tokens: ['USDT', 'ETH'], label: 'Rain Collateral Contract');

        $this->actingAs($this->owner())->put(route('finance.wallets.update', $wallet), [
            'label' => 'Rain Wallet', 'custodian' => 'self', 'is_active' => true, 'tokens' => ['USDT', 'ETH'],
        ])->assertSessionHasNoErrors();

        $this->assertSame([
            ['Rain Wallet · ETH (Ethereum)', 'Rain Wallet · ETH (Ethereum)'],
            ['Rain Wallet · USDT (Ethereum)', 'Rain Wallet · USDT (Ethereum)'],
        ], $this->names());
    }

    public function test_renaming_a_crypto_money_account_renames_its_gl_account(): void
    {
        $wallet = $this->wallet($this->entity(), label: 'Rain Collateral Contract');
        $money = $this->asset($wallet, 'USDT')->moneyAccount;

        $this->actingAs($this->userWithRole(SystemRole::Finance))
            ->put(route('finance.money-accounts.update', $money), ['name' => 'Rain Wallet · USDT (Ethereum)'])
            ->assertSessionHasNoErrors();

        $this->assertSame([
            ['Rain Collateral Contract · ETH (Ethereum)', 'Rain Collateral Contract · ETH (Ethereum)'],
            ['Rain Wallet · USDT (Ethereum)', 'Rain Wallet · USDT (Ethereum)'],
        ], $this->names());
    }

    public function test_names_given_on_purpose_are_kept(): void
    {
        $wallet = $this->wallet($this->entity(), tokens: ['USDT', 'ETH'], label: 'Treasury');
        $usdt = $this->asset($wallet, 'USDT')->moneyAccount;
        $eth = $this->asset($wallet, 'ETH')->moneyAccount;
        $usdt->update(['name' => 'Payroll float']);            // its own name
        $eth->glAccount->update(['name' => 'Ether reserve']);  // renamed in the chart

        $this->actingAs($this->owner())->put(route('finance.wallets.update', $wallet), [
            'label' => 'Main', 'custodian' => 'self', 'is_active' => true, 'tokens' => ['USDT', 'ETH'],
        ])->assertSessionHasNoErrors();

        $this->assertSame([
            ['Main · ETH (Ethereum)', 'Ether reserve'],
            ['Payroll float', 'Treasury · USDT (Ethereum)'],
        ], $this->names());
    }

    public function test_the_migration_catches_up_accounts_renamed_before(): void
    {
        $wallet = $this->wallet($this->entity(), tokens: ['USDT', 'ETH'], label: 'Rain Collateral Contract');
        $this->asset($wallet, 'USDT')->moneyAccount->update(['name' => 'Rain Wallet · USDT (Ethereum)']);
        $this->asset($wallet, 'ETH')->moneyAccount->glAccount->update(['name' => 'Ether reserve']);
        $this->asset($wallet, 'ETH')->moneyAccount->update(['name' => 'Rain Wallet · ETH (Ethereum)']);

        (require database_path('migrations/2027_01_07_100000_sync_wallet_account_names.php'))->up();

        $this->assertSame([
            ['Rain Wallet · ETH (Ethereum)', 'Ether reserve'],
            ['Rain Wallet · USDT (Ethereum)', 'Rain Wallet · USDT (Ethereum)'],
        ], $this->names());
    }
}
