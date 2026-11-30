<?php

namespace App\Console\Commands;

use App\Jobs\SyncWalletJob;
use App\Models\Wallet;
use Illuminate\Console\Command;

class SyncWalletsCommand extends Command
{
    protected $signature = 'wallets:sync {--wallet= : Only this wallet id} {--now : Run in this process instead of queueing}';

    protected $description = 'Import new on-chain transfers and balances of tracked wallets';

    public function handle(): int
    {
        $wallets = Wallet::query()->where('is_active', true)->when($this->option('wallet'), fn ($q, $id) => $q->whereKey($id))->get();

        foreach ($wallets as $wallet) {
            $this->option('now') ? SyncWalletJob::dispatchSync($wallet) : SyncWalletJob::dispatch($wallet);
            $this->line("→ {$wallet->label} ({$wallet->chain})");
        }

        return self::SUCCESS;
    }
}
