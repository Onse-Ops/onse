<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;

class WalletInboxSortTest extends CryptoTestCase
{
    public function test_the_inbox_sorts_by_amount_and_filters_by_currency(): void
    {
        $wallet = $this->wallet($this->entity());
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xa', self::WALLET, self::VENDOR, '5.02', at: '2026-01-15 10:00:00'),
            $this->transfer('0xb', self::WALLET, self::VENDOR, '800', at: '2026-01-14 10:00:00'),
            $this->transfer('0xc', self::OTHER, self::WALLET, '2000', at: '2026-01-13 10:00:00'),
        );
        app(SyncWallet::class)->handle($wallet);
        $this->actingAs($this->owner());

        $amounts = fn (array $query) => collect($this->get(route('finance.wallets.inbox', $query))->viewData('page')['props']['items']['data'])->pluck('amount')->all();

        $this->assertSame(['5.02', '800', '2000'], $amounts([]));                       // newest first
        $this->assertSame(['2000', '800', '5.02'], $amounts(['sort' => 'largest']));
        $this->assertSame(['5.02', '800', '2000'], $amounts(['sort' => 'smallest']));
        $this->assertSame(['2000', '800', '5.02'], $amounts(['sort' => 'oldest']));
        $this->assertSame([], $amounts(['currency' => 'ETH']));
        $this->assertSame(['2000', '800', '5.02'], $amounts(['currency' => 'usdt', 'sort' => 'largest']));
        $this->assertSame(['5.02', '800', '2000'], $amounts(['sort' => 'bogus']));      // unknown sort → newest
    }
}
