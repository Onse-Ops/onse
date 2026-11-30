<?php

namespace Tests\Feature\Crypto;

use App\Crypto\ChainClient;
use App\Crypto\ChainClients;
use App\Crypto\CreateWallet;
use App\Crypto\Transfer;
use App\Models\Entity;
use App\Models\Wallet;
use App\Models\WalletToken;
use Carbon\CarbonImmutable;
use Tests\Feature\Finance\LedgerTestCase;

abstract class CryptoTestCase extends LedgerTestCase
{
    protected FakeChainClient $chain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = new FakeChainClient;
        $this->app->instance(ChainClients::class, new class($this->chain) extends ChainClients
        {
            public function __construct(private readonly ChainClient $client) {}

            public function for(Wallet $wallet): ChainClient
            {
                return $this->client;
            }
        });
    }

    protected const WALLET = '0x1111111111111111111111111111111111111111';

    protected const OTHER = '0x2222222222222222222222222222222222222222';

    protected const VENDOR = '0x9999999999999999999999999999999999999999';

    protected function wallet(Entity $entity, string $address = self::WALLET, array $tokens = ['USDT'], string $label = 'Treasury'): Wallet
    {
        return app(CreateWallet::class)->handle($entity, 'ethereum', $address, $label, 'self', CarbonImmutable::parse('2026-01-01'), $tokens, null)->load('tokens.moneyAccount.glAccount', 'entity');
    }

    protected function token(Wallet $wallet, string $key): WalletToken
    {
        return $wallet->tokens()->where('token', $key)->firstOrFail();
    }

    protected function transfer(string $hash, string $from, string $to, string $amount, ?string $fee = null, int $log = 0, string $at = '2026-01-15 12:00:00'): Transfer
    {
        return new Transfer($hash, $log, 100, CarbonImmutable::parse($at), $from, $to, $amount, $fee, 100);
    }
}

class FakeChainClient implements ChainClient
{
    /** @var array<string, list<Transfer>> keyed "address|token" */
    public array $transfers = [];

    /** @var array<string, string> */
    public array $balances = [];

    public function add(Wallet $wallet, string $token, Transfer ...$transfers): void
    {
        $key = $wallet->address.'|'.$token;
        $this->transfers[$key] = [...($this->transfers[$key] ?? []), ...$transfers];
    }

    public function transfers(Wallet $wallet, WalletToken $token): array
    {
        return $this->transfers[$wallet->address.'|'.$token->token] ?? [];
    }

    public function balance(Wallet $wallet, WalletToken $token): string
    {
        return $this->balances[$wallet->address.'|'.$token->token] ?? '0';
    }
}
