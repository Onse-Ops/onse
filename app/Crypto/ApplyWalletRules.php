<?php

namespace App\Crypto;

use App\Ledger\LedgerException;
use App\Models\Wallet;
use App\Models\WalletRule;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Auto-categorise new inbox items of a wallet:
 *
 * 1. Movements between two tracked wallets of the same entity (same asset)
 *    become one posted transfer once both sides are imported.
 * 2. The first matching rule (lowest priority number) applies its action,
 *    posting immediately when the rule says so, else leaving a draft.
 *
 * Anything that cannot be booked automatically (no rate yet, ambiguous)
 * simply stays in the inbox, and so does what a person sent back to it
 * (`manual_only`: reopened, or its entry reversed).
 */
final class ApplyWalletRules
{
    private const BOOKED = 'booked';

    private const WAITING = 'waiting';

    private const NOT_INTERNAL = 'none';

    public function __construct(private readonly CategoriseTransaction $categorise) {}

    public function handle(Wallet $wallet): int
    {
        $applied = 0;
        $rules = WalletRule::query()->where('entity_id', $wallet->entity_id)->where('is_active', true)->orderBy('priority')->orderBy('id')->get();

        $pending = WalletTransaction::query()->pending()->where('wallet_id', $wallet->id)
            ->where('amount', '>', 0)->where('manual_only', false)
            ->orderBy('occurred_at')->get();

        foreach ($pending as $tx) {
            try {
                $internal = $this->internalTransfer($wallet, $tx);
                // An own-wallet transfer waiting for its other side must not
                // fall through to rules (it would be booked as expense/income).
                if ($internal === self::BOOKED || ($internal === self::NOT_INTERNAL && $this->rule($wallet, $tx, $rules))) {
                    $applied++;
                }
            } catch (LedgerException $e) {
                Log::info('Auto-categorisation skipped', ['wallet_transaction' => $tx->id, 'reason' => $e->getMessage()]);
            }
        }

        return $applied;
    }

    /**
     * @return self::BOOKED|self::WAITING|self::NOT_INTERNAL
     */
    private function internalTransfer(Wallet $wallet, WalletTransaction $tx): string
    {
        // The receiving side may be imported last: match from there too.
        if ($tx->direction === 'in') {
            $senderTracked = WalletToken::query()->where('currency_code', $tx->currency_code)
                ->whereHas('wallet', fn ($q) => $q->where('chain', $wallet->chain)->where('address', $tx->from_address)->where('entity_id', $wallet->entity_id))
                ->exists();
            if (! $senderTracked) {
                return self::NOT_INTERNAL;
            }

            $sender = WalletTransaction::query()->pending()->with('wallet')->where('manual_only', false)
                ->where('tx_hash', $tx->tx_hash)->where('direction', 'out')->where('currency_code', $tx->currency_code)
                ->whereHas('wallet', fn ($q) => $q->where('chain', $wallet->chain)->where('address', $tx->from_address)->where('entity_id', $wallet->entity_id))
                ->first();

            return $sender === null ? self::WAITING : $this->internalTransfer($sender->wallet, $sender);
        }

        if ($tx->direction !== 'out') {
            return self::NOT_INTERNAL;
        }

        $target = WalletToken::query()
            ->where('currency_code', $tx->currency_code)
            ->whereHas('wallet', fn ($q) => $q->where('chain', $wallet->chain)->where('address', $tx->to_address)->where('entity_id', $wallet->entity_id))
            ->first();

        if ($target === null) {
            return self::NOT_INTERNAL;
        }

        // Wait for the receiving wallet to import its side too.
        $mirrorExists = WalletTransaction::query()->pending()->where('manual_only', false)->where('tx_hash', $tx->tx_hash)->where('wallet_token_id', $target->id)->where('direction', 'in')->exists();
        if (! $mirrorExists) {
            return self::WAITING;
        }

        $this->categorise->handle($tx, 'transfer', [
            'money_account_id' => $target->money_account_id,
            'description' => __('Transfer between own wallets', [], 'en'),
        ], null, post: true);

        return self::BOOKED;
    }

    /**
     * @param  Collection<int, WalletRule>  $rules
     */
    private function rule(Wallet $wallet, WalletTransaction $tx, Collection $rules): bool
    {
        // First matching rule whose action fits the direction (an expense rule
        // never books an incoming transfer, and vice versa).
        $rule = $rules->first(fn (WalletRule $r) => $r->matches($tx, $wallet)
            && ! (in_array($r->action, ['expense', 'fee'], true) && $tx->direction !== 'out')
            && ! ($r->action === 'income' && $tx->direction !== 'in'));
        if ($rule === null) {
            return false;
        }

        $this->categorise->handle($tx, $rule->action, [
            'category_id' => $rule->category_id,
            'counterparty_id' => $rule->counterparty_id,
            'description' => $rule->description,
        ], null, post: $rule->auto_post, rule: $rule);

        return true;
    }
}
