<?php

namespace App\Crypto;

use App\Crypto\Clients\EtherscanClient;
use App\Crypto\Clients\TronGridClient;
use App\Models\Wallet;
use InvalidArgumentException;

/**
 * Picks the client for a wallet's chain family. Bound in the container so
 * tests can swap in a fake.
 */
class ChainClients
{
    public function for(Wallet $wallet): ChainClient
    {
        return match ($wallet->chainConfig()['family'] ?? null) {
            'evm' => app(EtherscanClient::class),
            'tron' => app(TronGridClient::class),
            default => throw new InvalidArgumentException("Unsupported chain {$wallet->chain}."),
        };
    }

    /** @return array<string, array<string, mixed>> */
    public static function chains(): array
    {
        return (array) config('crypto.chains');
    }

    /**
     * Native coin and allow-listed tokens of a chain.
     *
     * @return array<string, array{currency: string, decimals: int, contract: string|null}>
     */
    public static function assets(string $chain): array
    {
        $config = self::chains()[$chain] ?? null;
        if ($config === null) {
            return [];
        }

        $assets = ['native' => ['currency' => $config['native']['currency'], 'decimals' => (int) $config['native']['decimals'], 'contract' => null]];
        foreach ((array) ($config['tokens'] ?? []) as $symbol => $token) {
            $assets[$symbol] = ['currency' => (string) $symbol, 'decimals' => (int) $token['decimals'], 'contract' => (string) $token['contract']];
        }

        return $assets;
    }
}
