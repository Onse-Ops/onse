<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\WalletTransaction;

class DeleteEntityWithWalletTest extends CryptoTestCase
{
    public function test_an_entity_whose_wallet_was_never_booked_can_be_deleted(): void
    {
        $this->rate('USDT', '0.9', '2026-01-15');
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xspam', self::VENDOR, self::WALLET, '0.01'));
        app(SyncWallet::class)->handle($wallet);
        $owner = $this->owner();

        $tx = WalletTransaction::query()->sole();
        $this->actingAs($owner)->post(route('finance.wallets.inbox.categorise', $tx), ['action' => 'ignore'])->assertSessionHasNoErrors();
        $wallet->update(['is_active' => false]);

        $this->actingAs($owner)->get(route('holding.entities.edit', $hold))->assertInertia(fn ($p) => $p->where('deletable', true));
        $this->actingAs($owner)->delete(route('holding.entities.destroy', $hold))->assertSessionHasNoErrors();

        $this->assertNull(Entity::query()->find($hold->id));
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertSame(0, MoneyAccount::query()->count());
    }

    public function test_a_booked_wallet_keeps_its_entity(): void
    {
        $this->rate('USDT', '0.9', '2026-01-15');
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xpay', self::WALLET, self::VENDOR, '100'));
        app(SyncWallet::class)->handle($wallet);
        $owner = $this->owner();

        $tx = WalletTransaction::query()->sole();
        $this->actingAs($owner)->post(route('finance.wallets.inbox.categorise', $tx), [
            'action' => 'expense', 'category_id' => $this->account($hold, '6400')->id, 'description' => 'Hosting',
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->delete(route('holding.entities.destroy', $hold))->assertSessionHasErrors('entity');
        $this->assertNotNull($hold->fresh());
    }
}
