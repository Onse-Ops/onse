<?php

namespace App\Jobs;

use App\Crypto\SyncWallet;
use App\Models\Wallet;
use App\Modules\Module;
use App\Modules\Modules;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncWalletJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 240;

    public function __construct(public Wallet $wallet) {}

    /** One sync per wallet at a time. */
    public function uniqueId(): string
    {
        return (string) $this->wallet->id;
    }

    public function handle(SyncWallet $sync): void
    {
        try {
            // Queued before the wallets were turned off: nothing to sync any more.
            if ($this->wallet->is_active && Modules::on(Module::Crypto)) {
                $sync->handle($this->wallet);
            }
        } finally {
            $this->done();
        }
    }

    /** Killed (timeout) or out of tries: the wallet no longer shows as syncing. */
    public function failed(): void
    {
        $this->done();
    }

    private function done(): void
    {
        Wallet::query()->whereKey($this->wallet->id)->update(['sync_requested_at' => null]);
    }
}
