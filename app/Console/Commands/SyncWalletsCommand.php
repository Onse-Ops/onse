<?php

namespace App\Console\Commands;

use App\Jobs\SyncWalletJob;
use App\Models\Wallet;
use App\Modules\Module;

class SyncWalletsCommand extends ModuleCommand
{
    protected $signature = 'wallets:sync {--wallet= : Only this wallet id} {--now : Run in this process instead of queueing} {--full : Re-read the whole history from the start date (finds transfers a previous sync missed; nothing is duplicated)}';

    protected $description = 'Import new on-chain transfers and balances of tracked wallets';

    public function module(): Module
    {
        return Module::Crypto;
    }

    public function handle(): int
    {
        $wallets = Wallet::query()->where('is_active', true)->when($this->option('wallet'), fn ($q, $id) => $q->whereKey($id))->get();

        foreach ($wallets as $wallet) {
            if ($this->option('full')) {
                $wallet->tokens()->update(['cursor' => null]);
            }
            $before = $wallet->transactions()->count();
            $this->option('now') ? SyncWalletJob::dispatchSync($wallet) : SyncWalletJob::dispatch($wallet);
            $line = "→ {$wallet->label} ({$wallet->chain})";
            if ($this->option('now')) {
                $wallet->refresh();
                $line .= ': '.($wallet->transactions()->count() - $before).' new transfers'.($wallet->last_sync_error ? ", error: {$wallet->last_sync_error}" : '');
            }
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
