<?php

use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\WalletToken;
use Illuminate\Database\Migrations\Migration;

/**
 * Renaming a crypto money account used to leave its GL account (shown in
 * journals) under the old name. Where the GL account still has the
 * generated "{old label} · USDC (Ethereum)" form, it takes the new name.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = WalletToken::query()->pluck('money_account_id');

        MoneyAccount::query()->whereIn('id', $ids)->with('glAccount')->each(function (MoneyAccount $money) {
            $gl = $money->glAccount;
            if (! $gl instanceof GlAccount || $gl->name === $money->name) {
                return;
            }
            $asset = strstr($money->name, ' · ');
            if ($asset !== false && str_ends_with($gl->name, $asset)) {
                $gl->update(['name' => $money->name]);
            }
        });
    }

    public function down(): void
    {
        // Names only; nothing to undo.
    }
};
