<?php

namespace App\Jobs;

use App\Crypto\SyncWallet;
use App\Models\Wallet;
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
        if ($this->wallet->is_active) {
            $sync->handle($this->wallet);
        }
    }
}
