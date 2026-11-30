<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Models\WalletTransaction;

class WalletStartEarlierTest extends CryptoTestCase
{
    /** @return array<string, mixed> */
    private function form(string $syncFrom): array
    {
        return ['label' => 'Treasury', 'custodian' => 'self', 'is_active' => true, 'sync_from' => $syncFrom, 'tokens' => ['USDT']];
    }

    public function test_moving_the_start_earlier_imports_older_history_once(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold); // tracks from 2026-01-01
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xold', self::WALLET, self::VENDOR, '7500', at: '2025-10-28 10:00:00'),
            $this->transfer('0xnew', self::WALLET, self::VENDOR, '7500', at: '2026-01-28 10:00:00'),
        );
        app(SyncWallet::class)->handle($wallet);
        $this->assertSame(['0xnew'], WalletTransaction::query()->pluck('tx_hash')->all());

        $this->actingAs($this->owner());
        // Only earlier: a later date is refused.
        $this->put(route('finance.wallets.update', $wallet), $this->form('2026-02-01'))->assertSessionHasErrors('sync_from');

        $this->put(route('finance.wallets.update', $wallet), $this->form('2025-10-01'))->assertSessionHasNoErrors();
        $this->assertSame('2025-10-01', $wallet->fresh()->sync_from->toDateString());

        app(SyncWallet::class)->handle($wallet->fresh());
        $this->assertEqualsCanonicalizing(['0xold', '0xnew'], WalletTransaction::query()->pluck('tx_hash')->all());
    }

    public function test_an_opening_balance_blocks_importing_earlier_history(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $usdt = $this->token($wallet, 'USDT');
        $this->chain->balances[self::WALLET.'|USDT'] = '50';
        app(SyncWallet::class)->handle($wallet);
        $this->rate('USDT', '0.9', '2025-12-31');

        $this->actingAs($this->owner());
        $this->post(route('finance.wallets.opening', [$wallet, $usdt]))->assertSessionHasNoErrors();

        $this->put(route('finance.wallets.update', $wallet), $this->form('2025-10-01'))->assertSessionHasErrors('sync_from');
        $this->assertSame('2026-01-01', $wallet->fresh()->sync_from->toDateString());
    }
}
