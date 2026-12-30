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

    public function test_a_wallet_account_is_named_on_the_wallet_only(): void
    {
        $wallet = $this->wallet($this->entity(), label: 'Rain Collateral Contract');
        $money = $this->asset($wallet, 'USDT')->moneyAccount;
        $finance = $this->userWithRole(SystemRole::Finance);
        $this->actingAs($finance);

        // The form shows where the name comes from (finance also manages wallets, so it gets the link).
        $this->get(route('finance.money-accounts.edit', $money))->assertInertia(fn ($p) => $p
            ->where('account.wallet', ['id' => $wallet->id, 'label' => 'Rain Collateral Contract', 'editable' => true]));

        // A posted name is ignored; the rest still saves.
        $this->put(route('finance.money-accounts.update', $money), ['name' => 'Something else', 'notes' => 'collateral'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Rain Collateral Contract · USDT (Ethereum)', 'collateral'], [$money->fresh()->name, $money->fresh()->notes]);
        $this->assertSame('Rain Collateral Contract · USDT (Ethereum)', $money->fresh()->glAccount->name);
    }

    public function test_saving_the_wallet_brings_its_accounts_back_in_step(): void
    {
        // Accounts renamed by hand before the label was the one name.
        $wallet = $this->wallet($this->entity(), tokens: ['USDT', 'ETH'], label: 'Rain Collateral Contract');
        $this->asset($wallet, 'USDT')->moneyAccount->update(['name' => 'Rain Wallet · USDT (Ethereum)']);
        $this->asset($wallet, 'ETH')->moneyAccount->update(['name' => 'Payroll float']);
        $this->asset($wallet, 'ETH')->moneyAccount->glAccount->update(['name' => 'Ether reserve']); // named in the chart

        $this->actingAs($this->owner())->put(route('finance.wallets.update', $wallet), [
            'label' => 'Rain Wallet', 'custodian' => 'self', 'is_active' => true, 'tokens' => ['USDT', 'ETH'],
        ])->assertSessionHasNoErrors();

        $this->assertSame([
            ['Rain Wallet · ETH (Ethereum)', 'Ether reserve'],
            ['Rain Wallet · USDT (Ethereum)', 'Rain Collateral Contract · USDT (Ethereum)'],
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
