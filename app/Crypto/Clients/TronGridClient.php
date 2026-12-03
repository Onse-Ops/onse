<?php

namespace App\Crypto\Clients;

use App\Crypto\Address;
use App\Crypto\ChainClient;
use App\Crypto\Transfer;
use App\Crypto\Units;
use App\Models\Wallet;
use App\Models\WalletToken;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * TRON via TronGrid. Cursor = block timestamp in milliseconds.
 *
 * Native TRX: TransferContract movements, plus every other transaction this
 * wallet sent with a fee (e.g. the energy burnt by a USDT transfer) as a
 * zero-value native item. Tokens: TRC-20 transfer events (approvals skipped).
 */
final class TronGridClient implements ChainClient
{
    private const LIMIT = 200;

    private const MAX_PAGES = 10;

    private const MIN_INTERVAL_MS = 250;

    private const RATE_LIMIT_ATTEMPTS = 4;

    /** Shared by every instance in the process (a scheduled run syncs wallet after wallet). */
    private static float $lastRequestAt = 0.0;

    /** @var array<string, array<string, mixed>> address => account, one lookup per sync for all its assets */
    private array $accounts = [];

    public function transfers(Wallet $wallet, WalletToken $token): array
    {
        $since = $token->cursor ?? $wallet->sync_from->startOfDay()->getTimestampMs();

        return $token->isNative() ? $this->native($wallet, $token, $since) : $this->trc20($wallet, $token, $since);
    }

    public function balance(Wallet $wallet, WalletToken $token): string
    {
        $account = $this->accounts[$wallet->address] ??= (array) ($this->get("/v1/accounts/{$wallet->address}")['data'][0] ?? []);

        if ($token->isNative()) {
            return Units::fromBase((string) ($account['balance'] ?? 0), $token->decimals);
        }

        foreach ((array) ($account['trc20'] ?? []) as $entry) {
            if (isset($entry[$token->contract_address])) {
                return Units::fromBase((string) $entry[$token->contract_address], $token->decimals);
            }
        }

        return '0';
    }

    /** @return list<Transfer> */
    private function trc20(Wallet $wallet, WalletToken $token, int $since): array
    {
        $out = [];
        foreach ($this->pages("/v1/accounts/{$wallet->address}/transactions/trc20", ['contract_address' => $token->contract_address, 'min_timestamp' => $since]) as $row) {
            // The feed also lists approvals (often "unlimited": 2^256 − 1); they move nothing.
            if (($row['type'] ?? 'Transfer') !== 'Transfer') {
                continue;
            }
            $out[] = new Transfer(
                hash: (string) $row['transaction_id'],
                logIndex: (int) ($row['event_index'] ?? 0),
                block: null,
                at: CarbonImmutable::createFromTimestampMsUTC((int) $row['block_timestamp']),
                from: (string) $row['from'],
                to: (string) $row['to'],
                amount: Units::fromBase((string) $row['value'], (int) ($row['token_info']['decimals'] ?? $token->decimals)),
                fee: null,
                cursor: (int) $row['block_timestamp'],
                raw: $row,
            );
        }

        return $out;
    }

    /** @return list<Transfer> */
    private function native(Wallet $wallet, WalletToken $token, int $since): array
    {
        $out = [];
        foreach ($this->pages("/v1/accounts/{$wallet->address}/transactions", ['min_timestamp' => $since]) as $row) {
            $contract = $row['raw_data']['contract'][0] ?? [];
            $value = $contract['parameter']['value'] ?? [];
            $owner = Address::tronFromHex((string) ($value['owner_address'] ?? '')) ?? '';
            $isTransfer = ($contract['type'] ?? '') === 'TransferContract' && ($row['ret'][0]['contractRet'] ?? 'SUCCESS') === 'SUCCESS';
            $feeSun = (int) ($row['ret'][0]['fee'] ?? 0) ?: (int) ($row['energy_fee'] ?? 0) + (int) ($row['net_fee'] ?? 0);
            $paidFee = $owner === $wallet->address && $feeSun > 0;

            if (! $isTransfer && ! $paidFee) {
                continue;
            }

            $to = $isTransfer
                ? (Address::tronFromHex((string) ($value['to_address'] ?? '')) ?? '')
                : (Address::tronFromHex((string) ($value['contract_address'] ?? '')) ?? '');

            $out[] = new Transfer(
                hash: (string) $row['txID'],
                logIndex: 0,
                block: isset($row['blockNumber']) ? (int) $row['blockNumber'] : null,
                at: CarbonImmutable::createFromTimestampMsUTC((int) $row['block_timestamp']),
                from: $owner,
                to: $to,
                amount: $isTransfer ? Units::fromBase((string) ($value['amount'] ?? 0), $token->decimals) : '0',
                fee: $paidFee ? Units::fromBase((string) $feeSun, $token->decimals) : null,
                cursor: (int) $row['block_timestamp'],
                raw: $row,
            );
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function pages(string $path, array $params): array
    {
        $rows = [];
        $query = ['only_confirmed' => 'true', 'limit' => self::LIMIT, 'order_by' => 'block_timestamp,asc', ...$params];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $json = $this->get($path, $query);
            array_push($rows, ...array_values((array) ($json['data'] ?? [])));

            $fingerprint = $json['meta']['fingerprint'] ?? null;
            if (! $fingerprint) {
                break;
            }
            $query['fingerprint'] = $fingerprint;
        }

        return $rows;
    }

    /**
     * One GET, paced and patient: TronGrid allows a few requests a second
     * (fewer without an API key) and, when exceeded, answers 429 and
     * suspends the caller for some seconds. Wait that out and try again
     * instead of failing the whole sync.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $url = rtrim((string) config('crypto.providers.trongrid.url'), '/').$path;

        for ($attempt = 1; ; $attempt++) {
            $this->pace();
            $response = $this->http()->get($url, $query);

            if ($response->status() !== 429 || $attempt >= self::RATE_LIMIT_ATTEMPTS) {
                return (array) $response->throw()->json();
            }

            preg_match('/suspended for (\d+)\s*s/i', $response->body(), $m);
            Sleep::for(min(30, (int) ($m[1] ?? 5) + 1))->seconds();
        }
    }

    /** Space requests out: at most a few per second from this process. */
    private function pace(): void
    {
        $wait = self::$lastRequestAt + self::MIN_INTERVAL_MS / 1000 - microtime(true);
        if ($wait > 0) {
            Sleep::for((int) ceil($wait * 1000))->milliseconds();
        }
        self::$lastRequestAt = microtime(true);
    }

    private function http(): PendingRequest
    {
        return Http::timeout(20)->retry(2, 1000, fn ($e) => ! ($e instanceof RequestException && $e->response->status() === 429), throw: false)->acceptJson()
            ->withHeaders(array_filter(['TRON-PRO-API-KEY' => config('crypto.providers.trongrid.key')]));
    }
}
