<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Enums\SystemRole;
use App\Jobs\SyncWalletJob;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Queue;

class WalletSyncNowTest extends CryptoTestCase
{
    public function test_sync_now_is_queued_and_shows_until_the_job_is_done(): void
    {
        Queue::fake();
        $wallet = $this->wallet($this->entity());
        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '100'));
        $owner = $this->owner();

        $this->actingAs($this->userWithRole(SystemRole::Auditor))->post(route('finance.wallets.sync', $wallet))->assertForbidden();
        Queue::assertNothingPushed();

        $this->actingAs($owner)->post(route('finance.wallets.sync', $wallet))->assertSessionHasNoErrors();
        Queue::assertPushed(SyncWalletJob::class, fn (SyncWalletJob $job) => $job->wallet->is($wallet));
        $this->assertSame(0, WalletTransaction::query()->count());   // the request didn't wait for the chain
        $this->actingAs($owner)->get(route('finance.wallets.index'))->assertInertia(fn ($p) => $p->where('wallets.0.syncing', true));

        (new SyncWalletJob($wallet->fresh()))->handle(app(SyncWallet::class));

        $this->assertSame(1, WalletTransaction::query()->count());
        $this->actingAs($owner)->get(route('finance.wallets.index'))->assertInertia(fn ($p) => $p->where('wallets.0.syncing', false));
    }

    public function test_a_stale_request_stops_showing_as_syncing(): void
    {
        $wallet = $this->wallet($this->entity());
        $wallet->forceFill(['sync_requested_at' => now()->subHour()])->save();

        $this->actingAs($this->owner())->get(route('finance.wallets.index'))->assertInertia(fn ($p) => $p->where('wallets.0.syncing', false));
    }
}
