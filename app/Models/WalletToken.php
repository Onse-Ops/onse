<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $wallet_id
 * @property string $token 'native' or a token symbol
 * @property string|null $contract_address
 * @property string $currency_code
 * @property int $decimals
 * @property int $money_account_id
 * @property int|null $cursor
 * @property string|null $onchain_balance
 * @property CarbonImmutable|null $balance_checked_at
 */
class WalletToken extends Model
{
    protected $fillable = ['wallet_id', 'token', 'contract_address', 'currency_code', 'decimals', 'money_account_id', 'cursor', 'onchain_balance', 'balance_checked_at'];

    protected function casts(): array
    {
        return [
            'decimals' => 'integer',
            'cursor' => 'integer',
            'onchain_balance' => 'decimal:18',
            'balance_checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    public function isNative(): bool
    {
        return $this->token === 'native';
    }
}
