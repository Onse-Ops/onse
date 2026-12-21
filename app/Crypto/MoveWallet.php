<?php

namespace App\Crypto;

use App\Enums\MoneyAccountType;
use App\Ledger\ChartOfAccounts;
use App\Ledger\LedgerException;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\PaymentCard;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Move a wallet added under the wrong entity to the right one.
 *
 * Only while nothing of it is in the books (no journal lines on its accounts,
 * no bank import, commitment or payroll payment using them): posted
 * entries are immutable, so a booked wallet can't change hands. Each tracked
 * asset gets a new GL account under the target's crypto-assets header; the old,
 * unused GL accounts are removed (deactivated if something still points at them).
 * Imported transfers come along and stay in the inbox. Payment cards stay with
 * their company and no longer draw on the wallet.
 */
final class MoveWallet
{
    /** Why the wallet can't move, or null when it can. */
    public function blocker(Wallet $wallet): ?string
    {
        $moneyIds = $wallet->tokens()->pluck('money_account_id');
        $glIds = MoneyAccount::query()->whereIn('id', $moneyIds)->pluck('gl_account_id');

        if (JournalLine::query()->whereIn('gl_account_id', $glIds)->exists()) {
            return __('This wallet already has entries in the books, so it can only stay in its entity. Delete its drafts first; posted entries can’t be moved.');
        }

        foreach (['bank_imports', 'commitments', 'payroll_payments'] as $table) {
            if (DB::table($table)->whereIn('money_account_id', $moneyIds)->exists()) {
                return __('This wallet is used by bank imports, commitments or payroll payments, so it can’t be moved.');
            }
        }

        return null;
    }

    public function handle(Wallet $wallet, Entity $target, User $user): Wallet
    {
        return DB::transaction(function () use ($wallet, $target, $user) {
            $wallet = Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $from = $wallet->entity;

            if ($from->id === $target->id) {
                throw new LedgerException(__('The wallet already belongs to this entity.'), 'entity_id');
            }
            if (($reason = $this->blocker($wallet)) !== null) {
                throw new LedgerException($reason, 'entity_id');
            }

            $parent = ChartOfAccounts::system($target, MoneyAccountType::CryptoWallet->parentSystemKey());

            foreach ($wallet->tokens()->with('moneyAccount.glAccount')->get() as $token) {
                $money = $token->moneyAccount;
                $old = $money->glAccount;
                $gl = ChartOfAccounts::createChild($parent, $old->name, ['currency_code' => $old->currency_code]);
                $money->update(['entity_id' => $target->id, 'gl_account_id' => $gl->id]);
                $this->removeUnused($old);
                // One by one, so each card's history shows it.
                PaymentCard::query()->where('money_account_id', $money->id)->get()
                    ->each(fn (PaymentCard $card) => $card->update(['money_account_id' => null]));
            }

            // Items "categorised" into entries that were since deleted go back to the inbox.
            WalletTransaction::query()->where('wallet_id', $wallet->id)
                ->where('status', WalletTransaction::CATEGORISED)->whereNull('journal_entry_id')
                ->update(['status' => WalletTransaction::PENDING, 'wallet_rule_id' => null, 'resolved_by' => null, 'resolved_at' => null]);

            $wallet->update(['entity_id' => $target->id]);

            activity('finance')->performedOn($wallet)->causedBy($user)->event('wallet_moved')
                ->withProperties(['from' => $from->code, 'to' => $target->code])->log('wallet_moved');

            return $wallet->refresh();
        });
    }

    private function removeUnused(GlAccount $account): void
    {
        try {
            DB::transaction(fn () => $account->delete());
        } catch (QueryException) {
            $account->update(['is_active' => false]);
        }
    }
}
