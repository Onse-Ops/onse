<?php

namespace App\Crypto;

use App\Commitments\PaymentMatcher;
use App\Models\Wallet;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pull new transfers and balances for one wallet into the inbox, then run
 * the auto-rules. Idempotent: a transfer already imported is skipped.
 */
final class SyncWallet
{
    /** numeric(38,18) holds 20 integer digits. */
    private const MAX_AMOUNT = '100000000000000000000';

    public function __construct(
        private readonly ChainClients $clients,
        private readonly ApplyWalletRules $rules,
    ) {}

    /**
     * @return array{imported: int, error: string|null}
     */
    public function handle(Wallet $wallet): array
    {
        $client = $this->clients->for($wallet);
        $imported = 0;

        try {
            foreach ($wallet->tokens()->get() as $token) {
                $imported += $this->importToken($wallet, $token, $client->transfers($wallet, $token));

                $token->forceFill([
                    'onchain_balance' => $client->balance($wallet, $token),
                    'balance_checked_at' => now(),
                ])->save();
            }

            $wallet->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();
        } catch (Throwable $e) {
            Log::warning('Wallet sync failed', ['wallet' => $wallet->id, 'error' => $e->getMessage()]);
            $wallet->forceFill(['last_sync_error' => mb_substr($e->getMessage(), 0, 1000)])->save();

            return ['imported' => $imported, 'error' => $e->getMessage()];
        }

        $this->rules->handle($wallet);
        PaymentMatcher::runAfterCommit(array_values($wallet->tokens()->pluck('money_account_id')->all()));

        return ['imported' => $imported, 'error' => null];
    }

    /**
     * @param  list<Transfer>  $transfers
     */
    private function importToken(Wallet $wallet, WalletToken $token, array $transfers): int
    {
        $count = 0;
        $cursor = $token->cursor ?? 0;
        $syncFrom = $wallet->sync_from->startOfDay();

        DB::transaction(function () use ($wallet, $token, $transfers, &$count, &$cursor, $syncFrom) {
            foreach ($transfers as $t) {
                $cursor = max($cursor, $t->cursor);

                if ($t->at->lt($syncFrom)) {
                    continue;
                }

                $in = Address::equals($t->to, $wallet->address);
                $out = Address::equals($t->from, $wallet->address);
                if (! $in && ! $out) {
                    continue;
                }
                $direction = $in && $out ? 'self' : ($in ? 'in' : 'out');

                $exists = WalletTransaction::query()
                    ->where('wallet_token_id', $token->id)
                    ->where('tx_hash', $t->hash)
                    ->where('log_index', $t->logIndex)
                    ->where('direction', $direction)
                    ->exists();
                if ($exists) {
                    continue;
                }

                // No real value is this large (amounts hold up to 10^20): a
                // spam token or a misread event. Skip it rather than fail the sync.
                if (BigDecimal::of($t->amount)->abs()->isGreaterThanOrEqualTo(self::MAX_AMOUNT)) {
                    Log::warning('wallet sync skipped an impossible amount', ['wallet' => $wallet->id, 'token' => $token->token, 'hash' => $t->hash, 'amount' => $t->amount]);

                    continue;
                }

                // Nothing to book: no value and no fee.
                if (BigDecimal::of($t->amount)->isZero() && ($t->fee === null || BigDecimal::of($t->fee)->isZero())) {
                    continue;
                }

                WalletTransaction::query()->create([
                    'wallet_id' => $wallet->id,
                    'wallet_token_id' => $token->id,
                    'tx_hash' => $t->hash,
                    'log_index' => $t->logIndex,
                    'block_number' => $t->block,
                    'occurred_at' => $t->at,
                    'direction' => $direction,
                    'from_address' => $t->from,
                    'to_address' => $t->to,
                    'amount' => $t->amount,
                    'currency_code' => $token->currency_code,
                    'fee_amount' => $t->fee,
                    'fee_currency' => $t->fee !== null ? $token->currency_code : null,
                    'raw' => $t->raw,
                ]);
                $count++;
            }

            $token->forceFill(['cursor' => $cursor ?: null])->save();
        });

        return $count;
    }
}
