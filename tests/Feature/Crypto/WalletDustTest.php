<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Enums\SystemRole;
use App\Models\JournalEntry;
use App\Models\WalletTransaction;

class WalletDustTest extends CryptoTestCase
{
    public function test_dust_is_flagged_and_ignored_in_one_go(): void
    {
        $this->rate('USDT', '0.9', '2026-01-15');
        $this->rate('ETH', '3000', '2026-01-15');
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $other = $this->wallet($hold, self::OTHER, label: 'Ops');
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xdust1', self::VENDOR, self::WALLET, '0.000001'),
            $this->transfer('0xdust2', self::VENDOR, self::WALLET, '0.05', log: 1),   // 0.045 EUR
            $this->transfer('0xreal', self::VENDOR, self::WALLET, '0.2', log: 2),     // 0.18 EUR: not dust
            $this->transfer('0xout', self::WALLET, self::VENDOR, '0.01', log: 3),     // outgoing: ours, never dust
        );
        $this->chain->add($wallet, 'native', $this->transfer('0xeth', self::VENDOR, self::WALLET, '0.00001'));  // 0.03 EUR
        $this->chain->add($other, 'USDT', $this->transfer('0xotherdust', self::VENDOR, self::OTHER, '0.000002'));
        app(SyncWallet::class)->handle($wallet);
        app(SyncWallet::class)->handle($other);
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('finance.wallets.inbox'))->assertInertia(fn ($p) => $p
            ->where('dustCount', 4)
            ->where('items.data', fn ($items) => collect($items)->where('dust', true)->pluck('hash')->sort()->values()->all() === ['0xdust1', '0xdust2', '0xeth', '0xotherdust']));
        $this->actingAs($owner)->get(route('finance.wallets.inbox', ['wallet' => $other->id]))->assertInertia(fn ($p) => $p->where('dustCount', 1));

        // Nobody without the right to resolve sees or ignores dust.
        $auditor = $this->userWithRole(SystemRole::Auditor);
        $this->actingAs($auditor)->get(route('finance.wallets.inbox'))->assertInertia(fn ($p) => $p->where('dustCount', 0));
        $this->actingAs($auditor)->post(route('finance.wallets.inbox.bulk'), ['action' => 'dust']);
        $this->assertSame(0, WalletTransaction::query()->where('status', 'ignored')->count());

        // Limited to the wallet in view, then everything.
        $this->actingAs($owner)->post(route('finance.wallets.inbox.bulk'), ['action' => 'dust', 'wallet' => $wallet->id])->assertSessionHasNoErrors();
        $this->assertSame(['0xdust1', '0xdust2', '0xeth'], WalletTransaction::query()->where('status', 'ignored')->orderBy('tx_hash')->pluck('tx_hash')->all());
        $this->actingAs($owner)->post(route('finance.wallets.inbox.bulk'), ['action' => 'dust'])->assertSessionHasNoErrors();
        $this->assertSame(4, WalletTransaction::query()->where('status', 'ignored')->count());
        $this->assertSame(['0xout', '0xreal'], WalletTransaction::query()->pending()->orderBy('tx_hash')->pluck('tx_hash')->all());
        $this->assertSame(0, JournalEntry::query()->count());
    }
}
