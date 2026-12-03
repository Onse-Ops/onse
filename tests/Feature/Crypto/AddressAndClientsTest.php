<?php

namespace Tests\Feature\Crypto;

use App\Crypto\Address;
use App\Crypto\Clients\EtherscanClient;
use App\Crypto\Clients\TronGridClient;
use App\Crypto\CreateWallet;
use App\Crypto\Units;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval as Duration;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Feature\Finance\LedgerTestCase;

class AddressAndClientsTest extends LedgerTestCase
{
    public function test_address_validation_and_conversion(): void
    {
        $this->assertSame('0xabcdef0123456789abcdef0123456789abcdef01', Address::normalize('evm', '0xABCDEF0123456789abcdef0123456789ABCDEF01'));
        $this->assertNull(Address::normalize('evm', '0x123'));

        // USDT-TRC20 contract: a known base58 ↔ hex pair.
        $this->assertTrue(Address::isTron('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'));
        $this->assertFalse(Address::isTron('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6u')); // bad checksum
        $this->assertSame('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', Address::tronFromHex('41a614f803b6fd780986a42c78ec9c7f77e6ded13c'));
        $this->assertNull(Address::normalize('tron', '0xa614f803b6fd780986a42c78ec9c7f77e6ded13c'));
    }

    public function test_units(): void
    {
        $this->assertSame('1.5', Units::fromBase('1500000', 6));
        $this->assertSame('0.000000000000000001', Units::fromBase('1', 18));
        $this->assertSame('0', Units::fromBase('0', 18));
    }

    public function test_etherscan_client_maps_native_internal_and_token_transfers(): void
    {
        config(['crypto.providers.etherscan.key' => 'test']);
        $wallet = app(CreateWallet::class)->handle($this->entity(), 'ethereum', '0x1111111111111111111111111111111111111111', 'W', 'self', CarbonImmutable::parse('2026-01-01'), ['USDT'], null);
        $w = '0x1111111111111111111111111111111111111111';

        Http::fake(function ($request) use ($w) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            $result = match ($q['action'] ?? '') {
                'getblocknobytime' => '19000000',
                'txlist' => [
                    // Sent a USDT transfer: zero value, fee paid.
                    ['hash' => '0xAAA', 'blockNumber' => '19000010', 'timeStamp' => '1768000000', 'from' => $w, 'to' => '0xdac17f958d2ee523a2206206994597c13d831ec7', 'value' => '0', 'gasUsed' => '50000', 'gasPrice' => '20000000000', 'isError' => '0'],
                    // Received 0.5 ETH.
                    ['hash' => '0xBBB', 'blockNumber' => '19000020', 'timeStamp' => '1768000100', 'from' => '0x9999999999999999999999999999999999999999', 'to' => $w, 'value' => '500000000000000000', 'gasUsed' => '21000', 'gasPrice' => '1', 'isError' => '0'],
                    // Someone else's zero-value call to us: ignored.
                    ['hash' => '0xCCC', 'blockNumber' => '19000030', 'timeStamp' => '1768000200', 'from' => '0x8888888888888888888888888888888888888888', 'to' => $w, 'value' => '0', 'gasUsed' => '1', 'gasPrice' => '1', 'isError' => '0'],
                ],
                'txlistinternal' => [['hash' => '0xDDD', 'blockNumber' => '19000040', 'timeStamp' => '1768000300', 'from' => '0x7777777777777777777777777777777777777777', 'to' => $w, 'value' => '1000000000000000000', 'isError' => '0', 'traceId' => '0_1']],
                'tokentx' => [['hash' => '0xAAA', 'blockNumber' => '19000010', 'timeStamp' => '1768000000', 'from' => $w, 'to' => '0x9999999999999999999999999999999999999999', 'value' => '250000000', 'logIndex' => '7']],
                'balance' => '1500000000000000000',
                'tokenbalance' => '750000000',
                default => [],
            };

            return Http::response(['status' => '1', 'message' => 'OK', 'result' => $result]);
        });

        $client = app(EtherscanClient::class);
        $native = $client->transfers($wallet, $wallet->tokens()->where('token', 'native')->first());
        $this->assertCount(3, $native);
        $this->assertSame('0', $native[0]->amount);
        $this->assertSame('0.001', $native[0]->fee); // 50 000 × 20 gwei
        $this->assertSame('0.5', $native[1]->amount);
        $this->assertNull($native[1]->fee);
        $this->assertSame('1', $native[2]->amount); // internal

        $usdt = $client->transfers($wallet, $wallet->tokens()->where('token', 'USDT')->first());
        $this->assertSame('250', $usdt[0]->amount);
        $this->assertSame(7, $usdt[0]->logIndex);

        $this->assertSame('1.5', $client->balance($wallet, $wallet->tokens()->where('token', 'native')->first()));
        $this->assertSame('750', $client->balance($wallet, $wallet->tokens()->where('token', 'USDT')->first()));
    }

    public function test_etherscan_token_transfers_without_log_index_stay_distinct(): void
    {
        config(['crypto.providers.etherscan.key' => 'test']);
        $wallet = app(CreateWallet::class)->handle($this->entity(), 'ethereum', '0x1111111111111111111111111111111111111111', 'W', 'self', CarbonImmutable::parse('2026-01-01'), ['USDT'], null);
        $w = '0x1111111111111111111111111111111111111111';
        $row = ['hash' => '0xAAA', 'blockNumber' => '19000010', 'timeStamp' => '1768000000', 'from' => $w, 'to' => '0x9999999999999999999999999999999999999999', 'value' => '250000000'];

        Http::fake(function ($request) use ($row) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return Http::response(['status' => '1', 'message' => 'OK', 'result' => match ($q['action'] ?? '') {
                'getblocknobytime' => '19000000',
                // Two identical transfers in one transaction, no logIndex field.
                'tokentx' => [$row, $row, [...$row, 'value' => '1000000']],
                default => [],
            }]);
        });

        $usdt = $wallet->tokens()->where('token', 'USDT')->first();
        $first = app(EtherscanClient::class)->transfers($wallet, $usdt);
        $again = app(EtherscanClient::class)->transfers($wallet, $usdt);

        $this->assertCount(3, array_unique(array_map(fn ($t) => $t->logIndex, $first)));
        $this->assertSame(array_map(fn ($t) => $t->logIndex, $first), array_map(fn ($t) => $t->logIndex, $again)); // stable across syncs
    }

    public function test_etherscan_errors_are_reported(): void
    {
        $wallet = app(CreateWallet::class)->handle($this->entity(), 'base', '0x1111111111111111111111111111111111111111', 'W', 'self', CarbonImmutable::parse('2026-01-01'), [], null);
        Http::fake(['*' => Http::response(['status' => '0', 'message' => 'NOTOK', 'result' => 'Invalid API Key'])]);

        $this->expectExceptionMessage('Invalid API Key');
        app(EtherscanClient::class)->balance($wallet, $wallet->tokens()->first());
    }

    public function test_trongrid_client_maps_trc20_and_native(): void
    {
        $address = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'; // any valid address will do
        $wallet = app(CreateWallet::class)->handle($this->entity(), 'tron', $address, 'T', 'self', CarbonImmutable::parse('2026-01-01'), ['USDT'], null);

        Http::fake([
            'api.trongrid.io/v1/accounts/*/transactions/trc20*' => Http::response(['data' => [
                // An unlimited approval in the same feed: not a transfer.
                ['transaction_id' => 'h0', 'type' => 'Approval', 'block_timestamp' => 1767999000000, 'from' => $address, 'to' => 'TJ4KeiGTvTX4wRUgLAriwr8rGLaurmVkdZ', 'value' => '115792089237316195423570985008687907853269984665640564039457584007913129639935', 'token_info' => ['decimals' => 6]],
                ['transaction_id' => 'h1', 'type' => 'Transfer', 'block_timestamp' => 1768000000000, 'from' => $address, 'to' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', 'value' => '1000000', 'token_info' => ['decimals' => 6]],
            ], 'meta' => []]),
            'api.trongrid.io/v1/accounts/*/transactions*' => Http::response(['data' => [
                // USDT send: TriggerSmartContract with a fee → fee-only item.
                ['txID' => 'h1', 'block_timestamp' => 1768000000000, 'blockNumber' => 1, 'ret' => [['contractRet' => 'SUCCESS', 'fee' => 13844000]],
                    'raw_data' => ['contract' => [['type' => 'TriggerSmartContract', 'parameter' => ['value' => ['owner_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c', 'contract_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c']]]]]],
                // Incoming TRX.
                ['txID' => 'h2', 'block_timestamp' => 1768000100000, 'blockNumber' => 2, 'ret' => [['contractRet' => 'SUCCESS', 'fee' => 0]],
                    'raw_data' => ['contract' => [['type' => 'TransferContract', 'parameter' => ['value' => ['owner_address' => '41f0cc5a2a84cd0f68ed1667070934542d673acbd8', 'to_address' => '41a614f803b6fd780986a42c78ec9c7f77e6ded13c', 'amount' => 25000000]]]]]],
            ], 'meta' => []]),
            'api.trongrid.io/v1/accounts/*' => Http::response(['data' => [['balance' => 5000000, 'trc20' => [['TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t' => '42000000']]]]]),
        ]);

        $client = app(TronGridClient::class);
        $usdt = $client->transfers($wallet, $wallet->tokens()->where('token', 'USDT')->first());
        $this->assertCount(1, $usdt);
        $this->assertSame('1', $usdt[0]->amount);

        $native = $client->transfers($wallet, $wallet->tokens()->where('token', 'native')->first());
        $this->assertSame(['0', '25'], array_map(fn ($t) => $t->amount, $native));
        $this->assertSame('13.844', $native[0]->fee);
        $this->assertSame($address, $native[1]->to);

        $this->assertSame('5', $client->balance($wallet, $wallet->tokens()->where('token', 'native')->first()));
        $this->assertSame('42', $client->balance($wallet, $wallet->tokens()->where('token', 'USDT')->first()));
    }

    public function test_trongrid_waits_out_its_rate_limit_instead_of_failing(): void
    {
        Sleep::fake();
        $address = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
        $wallet = app(CreateWallet::class)->handle($this->entity(), 'tron', $address, 'T', 'self', CarbonImmutable::parse('2026-01-01'), ['USDT'], null);
        Http::fake([
            'api.trongrid.io/v1/accounts/*/transactions/trc20*' => Http::sequence()
                ->push(['Error' => 'The user exceeds the frequency limit(500), and the query server is suspended for 8 s'], 429)
                ->push(['data' => [
                    ['transaction_id' => 'h1', 'type' => 'Transfer', 'block_timestamp' => 1768000000000, 'from' => $address, 'to' => 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', 'value' => '1000000', 'token_info' => ['decimals' => 6]],
                ], 'meta' => []]),
        ]);

        $usdt = app(TronGridClient::class)->transfers($wallet, $wallet->tokens()->where('token', 'USDT')->first());

        $this->assertSame('1', $usdt[0]->amount);
        Sleep::assertSlept(fn (Duration $d) => $d->totalSeconds === 9.0, 1);
    }
}
