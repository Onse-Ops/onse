<?php

namespace App\Crypto;

use App\Models\Wallet;
use App\Models\WalletToken;

interface ChainClient
{
    /**
     * Transfers of $token in or out of $wallet after its cursor, oldest first.
     *
     * @return list<Transfer>
     */
    public function transfers(Wallet $wallet, WalletToken $token): array;

    /** Current balance as a decimal string (scaled by decimals). */
    public function balance(Wallet $wallet, WalletToken $token): string;
}
