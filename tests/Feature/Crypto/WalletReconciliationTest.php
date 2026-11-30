<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Models\WalletTransaction;

class WalletReconciliationTest extends CryptoTestCase
{
    public function test_the_gap_explained_by_the_inbox_is_shown_apart(): void
    {
        $wallet = $this->wallet($this->entity());
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xout1', self::WALLET, self::VENDOR, '2000', at: '2026-01-14 10:00:00'),
            $this->transfer('0xout2', self::WALLET, self::VENDOR, '300', at: '2026-01-15 10:00:00'),
        );
        $this->chain->balances[self::WALLET.'|USDT'] = '-2300'; // nothing booked yet: books 0, chain −2300
        app(SyncWallet::class)->handle($wallet);

        $this->actingAs($this->owner());
        $usdt = fn () => collect($this->get(route('finance.wallets.index'))->viewData('page')['props']['wallets'][0]['tokens'])->firstWhere('currency', 'USDT');

        $this->assertSame('-2300', $usdt()['difference']);
        $this->assertSame('-2300', $usdt()['inbox']);
        $this->assertSame('0', $usdt()['unexplained']);

        // A transfer the chain shows but nobody imported stays unexplained.
        $this->chain->balances[self::WALLET.'|USDT'] = '-2350';
        app(SyncWallet::class)->handle($wallet->fresh());
        $this->assertSame('-50', $usdt()['unexplained']);
    }

    public function test_a_full_resync_recovers_a_missed_transfer_without_duplicates(): void
    {
        $wallet = $this->wallet($this->entity());
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xa', self::WALLET, self::VENDOR, '2000', at: '2026-01-14 10:00:00'),
            $this->transfer('0xb', self::OTHER, self::WALLET, '50000', at: '2026-01-15 10:00:00'),
        );
        app(SyncWallet::class)->handle($wallet);
        WalletTransaction::query()->where('tx_hash', '0xb')->delete(); // as if a sync had skipped it

        $this->artisan('wallets:sync', ['--wallet' => $wallet->id, '--now' => true, '--full' => true])
            ->expectsOutputToContain('1 new transfers')->assertSuccessful();

        $this->assertEqualsCanonicalizing(['0xa', '0xb'], WalletTransaction::query()->where('wallet_token_id', $this->token($wallet, 'USDT')->id)->pluck('tx_hash')->all());
    }
}
