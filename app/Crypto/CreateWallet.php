<?php

namespace App\Crypto;

use App\Enums\MoneyAccountType;
use App\Ledger\ChartOfAccounts;
use App\Ledger\LedgerException;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletToken;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Register a wallet: one money account (and GL account) per tracked asset.
 * The native coin is always tracked — network fees are paid in it.
 */
final class CreateWallet
{
    /**
     * @param  list<string>  $tokens  token keys from the chain config ('native' is implied)
     */
    public function handle(Entity $entity, string $chain, string $address, string $label, string $custodian, CarbonImmutable $syncFrom, array $tokens, ?User $user): Wallet
    {
        $config = ChainClients::chains()[$chain] ?? null;
        if ($config === null) {
            throw new LedgerException(__('Unsupported chain.'), 'chain');
        }

        $normalized = Address::normalize((string) $config['family'], $address);
        if ($normalized === null) {
            throw new LedgerException(__('This is not a valid :chain address.', ['chain' => $config['name']]), 'address');
        }

        if (Wallet::query()->where('chain', $chain)->where('address', $normalized)->exists()) {
            throw new LedgerException(__('This wallet is already tracked.'), 'address');
        }

        return DB::transaction(function () use ($entity, $chain, $normalized, $label, $custodian, $syncFrom, $tokens, $user) {
            $wallet = Wallet::query()->create([
                'entity_id' => $entity->id,
                'chain' => $chain,
                'address' => $normalized,
                'label' => $label,
                'custodian' => $custodian,
                'sync_from' => $syncFrom->toDateString(),
                'created_by' => $user?->id,
            ]);

            $this->addTokens($wallet, ['native', ...$tokens]);

            return $wallet;
        });
    }

    /**
     * A wallet's money accounts are named after it, one per asset:
     * "Treasury · USDC (Ethereum)". The wallet label is the one name to edit.
     */
    public static function accountName(Wallet $wallet, string $currency): string
    {
        $chainName = (string) ($wallet->chainConfig()['name'] ?? $wallet->chain);

        return "{$wallet->label} · {$currency} ({$chainName})";
    }

    /**
     * Start tracking more assets of an existing wallet (idempotent).
     *
     * @param  list<string>  $tokens
     */
    public function addTokens(Wallet $wallet, array $tokens): void
    {
        $assets = ChainClients::assets($wallet->chain);
        $existing = $wallet->tokens()->pluck('token')->all();
        $chainName = (string) ($wallet->chainConfig()['name'] ?? $wallet->chain);

        foreach (array_unique($tokens) as $key) {
            if (in_array($key, $existing, true) || ! isset($assets[$key])) {
                continue;
            }

            $asset = $assets[$key];
            $name = self::accountName($wallet, $asset['currency']);
            $gl = ChartOfAccounts::createChild(
                ChartOfAccounts::system($wallet->entity, MoneyAccountType::CryptoWallet->parentSystemKey()),
                $name,
                ['currency_code' => $asset['currency']],
            );

            $money = MoneyAccount::query()->create([
                'entity_id' => $wallet->entity_id,
                'gl_account_id' => $gl->id,
                'name' => $name,
                'type' => MoneyAccountType::CryptoWallet,
                'currency_code' => $asset['currency'],
                'institution' => $chainName,
                'identifier' => $wallet->address,
            ]);

            WalletToken::query()->create([
                'wallet_id' => $wallet->id,
                'token' => $key,
                'contract_address' => $asset['contract'],
                'currency_code' => $asset['currency'],
                'decimals' => $asset['decimals'],
                'money_account_id' => $money->id,
            ]);
        }
    }
}
