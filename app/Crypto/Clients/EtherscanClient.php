<?php

namespace App\Crypto\Clients;

use App\Crypto\ChainClient;
use App\Crypto\Transfer;
use App\Crypto\Units;
use App\Models\Wallet;
use App\Models\WalletToken;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * All EVM chains through the Etherscan V2 multichain API.
 *
 * Native coin: normal transactions (value + the fee this wallet paid, so a
 * token transfer's gas shows up as a zero-value native item) and internal
 * transactions (contract → wallet payouts). Tokens: ERC-20 Transfer events.
 */
final class EtherscanClient implements ChainClient
{
    private const PAGE = 1000;

    private const MAX_PAGES = 10;

    public function transfers(Wallet $wallet, WalletToken $token): array
    {
        $start = $token->cursor ?? $this->blockAt($wallet, $wallet->sync_from->startOfDay());

        if ($token->isNative()) {
            $normal = $this->native($wallet, $token, $start);
            $internal = $this->internal($wallet, $token, $start);

            // Two lists share one cursor. If either hit the page cap, keep only
            // what both lists fully cover, so the next sync resumes from the
            // capped list's last block and nothing in between is skipped.
            $caps = array_filter([$this->cappedAt($normal), $this->cappedAt($internal)]);
            $all = [...$normal, ...$internal];

            return $caps === [] ? $all : array_values(array_filter($all, fn (Transfer $t) => $t->cursor <= min($caps)));
        }

        $out = [];
        $seen = [];
        foreach ($this->pages($wallet, ['action' => 'tokentx', 'contractaddress' => $token->contract_address, 'startblock' => $start]) as $row) {
            $out[] = new Transfer(
                hash: strtolower($row['hash']),
                logIndex: $this->tokenLogIndex($row, $seen),
                block: (int) $row['blockNumber'],
                at: CarbonImmutable::createFromTimestampUTC((int) $row['timeStamp']),
                from: strtolower($row['from']),
                to: strtolower($row['to']),
                amount: Units::fromBase((string) $row['value'], $token->decimals),
                fee: null,
                cursor: (int) $row['blockNumber'],
                raw: $row,
            );
        }

        return $out;
    }

    public function balance(Wallet $wallet, WalletToken $token): string
    {
        $params = $token->isNative()
            ? ['module' => 'account', 'action' => 'balance', 'address' => $wallet->address, 'tag' => 'latest']
            : ['module' => 'account', 'action' => 'tokenbalance', 'contractaddress' => $token->contract_address, 'address' => $wallet->address, 'tag' => 'latest'];

        return Units::fromBase((string) $this->call($wallet, $params), $token->decimals);
    }

    /** @return list<Transfer> */
    private function native(Wallet $wallet, WalletToken $token, int $start): array
    {
        $out = [];
        foreach ($this->pages($wallet, ['action' => 'txlist', 'startblock' => $start]) as $row) {
            $from = strtolower($row['from']);
            $failed = ($row['isError'] ?? '0') === '1';
            $value = $failed ? '0' : (string) $row['value'];
            $paidFee = $from === $wallet->address;
            $fee = $paidFee ? (string) BigInteger::of((string) $row['gasUsed'])->multipliedBy((string) $row['gasPrice']) : null;

            // Nothing moved and nothing paid: not ours to book.
            if ($value === '0' && ! $paidFee) {
                continue;
            }

            $out[] = new Transfer(
                hash: strtolower($row['hash']),
                logIndex: 0,
                block: (int) $row['blockNumber'],
                at: CarbonImmutable::createFromTimestampUTC((int) $row['timeStamp']),
                from: $from,
                to: strtolower((string) ($row['to'] ?: $row['contractAddress'] ?? '')),
                amount: Units::fromBase($value, $token->decimals),
                fee: $fee !== null ? Units::fromBase($fee, $token->decimals) : null,
                cursor: (int) $row['blockNumber'],
                raw: $row,
            );
        }

        return $out;
    }

    /** @return list<Transfer> */
    private function internal(Wallet $wallet, WalletToken $token, int $start): array
    {
        $out = [];
        foreach ($this->pages($wallet, ['action' => 'txlistinternal', 'startblock' => $start]) as $row) {
            if (($row['isError'] ?? '0') === '1' || (string) $row['value'] === '0') {
                continue;
            }

            $out[] = new Transfer(
                hash: strtolower($row['hash']),
                // Internal calls share the parent hash: a stable index from the
                // trace id (e.g. "0_1_1"), never the list position.
                logIndex: 2_000_000_000 + (crc32((string) ($row['traceId'] ?? ($row['from'].'|'.$row['to'].'|'.$row['value']))) % 2_000_000_000),
                block: (int) $row['blockNumber'],
                at: CarbonImmutable::createFromTimestampUTC((int) $row['timeStamp']),
                from: strtolower($row['from']),
                to: strtolower($row['to']),
                amount: Units::fromBase((string) $row['value'], $token->decimals),
                fee: null,
                cursor: (int) $row['blockNumber'],
                raw: $row,
            );
        }

        return $out;
    }

    /**
     * Position of a token transfer in its transaction. Etherscan's tokentx
     * does not always return `logIndex`; without it, derive a stable index
     * from the transfer itself (and its occurrence, so identical transfers
     * in one transaction stay apart). A transaction is always returned whole
     * (paging is by block), so the same transfer gets the same index on
     * every sync.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $seen
     */
    private function tokenLogIndex(array $row, array &$seen): int
    {
        if (is_numeric($row['logIndex'] ?? null)) {
            return (int) $row['logIndex'];
        }

        $key = strtolower((string) $row['hash']).'|'.strtolower((string) ($row['from'] ?? '')).'|'.strtolower((string) ($row['to'] ?? '')).'|'.($row['value'] ?? '');
        $n = $seen[$key] = ($seen[$key] ?? 0) + 1;

        return 1_000_000_000 + (crc32($key.'|'.$n) % 1_000_000_000);
    }

    /**
     * Block of the last transfer when the list was cut at the page cap.
     *
     * @param  list<Transfer>  $transfers
     */
    private function cappedAt(array $transfers): ?int
    {
        return count($transfers) >= self::PAGE * self::MAX_PAGES ? end($transfers)->cursor : null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function pages(Wallet $wallet, array $params): array
    {
        $rows = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $result = $this->call($wallet, ['module' => 'account', 'address' => $wallet->address, 'endblock' => 99999999, 'sort' => 'asc', 'page' => $page, 'offset' => self::PAGE, ...$params]);
            $batch = is_array($result) ? array_values($result) : [];
            array_push($rows, ...$batch);

            if (count($batch) < self::PAGE) {
                break;
            }
        }

        return $rows;
    }

    private function blockAt(Wallet $wallet, CarbonImmutable $at): int
    {
        if ($at->isFuture()) {
            $at = CarbonImmutable::now();
        }

        return (int) $this->call($wallet, ['module' => 'block', 'action' => 'getblocknobytime', 'timestamp' => $at->getTimestamp(), 'closest' => 'after']);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function call(Wallet $wallet, array $params): mixed
    {
        $chainId = $wallet->chainConfig()['chain_id'] ?? null;
        if ($chainId === null) {
            throw new RuntimeException("Chain {$wallet->chain} is not an EVM chain.");
        }

        $json = $this->http()->get((string) config('crypto.providers.etherscan.url'), [
            'chainid' => $chainId,
            ...$params,
            'apikey' => config('crypto.providers.etherscan.key'),
        ])->throw()->json();

        // status 0 with "No transactions found" is an empty page, not an error.
        if (($json['status'] ?? '1') === '0' && ! str_contains(strtolower((string) ($json['message'] ?? '')), 'no transactions')) {
            throw new RuntimeException('Etherscan: '.(is_string($json['result'] ?? null) ? $json['result'] : ($json['message'] ?? 'error')));
        }

        return $json['result'] ?? [];
    }

    private function http(): PendingRequest
    {
        return Http::timeout(20)->retry(2, 1000, throw: false)->acceptJson();
    }
}
