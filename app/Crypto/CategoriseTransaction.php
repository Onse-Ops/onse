<?php

namespace App\Crypto;

use App\Enums\AccountType;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Ledger\Approvals;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntryChanges;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Operations\OperationSupport;
use App\Ledger\Operations\RecordIntercompanyTransfer;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\PayrollPayment;
use App\Models\PayrollRefund;
use App\Models\User;
use App\Models\WalletRule;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turn an inbox item into books.
 *
 *   expense       out → Dr category, Cr wallet
 *   income        in  → Dr wallet,   Cr category
 *   fee           (fee-only item) → Dr Network fees, Cr wallet's native coin
 *   transfer      to/from another money account of the same entity
 *   intercompany  out to another entity's money account (linked pair)
 *   link          already booked elsewhere: just point at that entry
 *   ignore        spam, dust, not ours
 *
 * Any network fee of the same transaction (the zero-value native item of a
 * token transfer) is booked in the same entry and resolved with it.
 */
final class CategoriseTransaction
{
    public const ACTIONS = ['expense', 'income', 'fee', 'transfer', 'intercompany', 'link', 'ignore'];

    public function __construct(
        private readonly Ledger $ledger,
        private readonly OperationSupport $support,
        private readonly RecordIntercompanyTransfer $intercompany,
    ) {}

    /**
     * @param  array<string, mixed>  $input  category_id, counterparty_id, description, money_account_id, amount_other, rate, journal_entry_id…
     */
    public function handle(WalletTransaction $tx, string $action, array $input, ?User $user, bool $post, ?WalletRule $rule = null): ?JournalEntry
    {
        return DB::transaction(function () use ($tx, $action, $input, $user, $post, $rule) {
            /** @var WalletTransaction $tx */
            $tx = WalletTransaction::query()->with(['wallet.entity', 'walletToken.moneyAccount.glAccount'])->whereKey($tx->id)->lockForUpdate()->firstOrFail();

            if ($tx->status !== WalletTransaction::PENDING) {
                throw new LedgerException(__('This transaction is already resolved. Reopen it first.'), 'action');
            }

            if ($action === 'ignore') {
                $this->resolve(collect([$tx]), WalletTransaction::IGNORED, null, $user, $rule);

                return null;
            }

            if ($action === 'link') {
                // A draft that books this transfer is posted as it is linked.
                $draft = JournalEntry::query()->whereKey((int) ($input['journal_entry_id'] ?? 0))
                    ->where('entity_id', $tx->wallet->entity_id)->where('status', JournalStatus::Draft)->first();
                if ($draft !== null) {
                    if ($user === null) {
                        throw new LedgerException(__('Choose a posted, not reversed entry of this entity.'), 'journal_entry_id');
                    }
                    $this->checkMoves($tx, $draft);
                    app(EntryChanges::class)->post($draft, $user);
                }
                $entry = $this->linkable($tx, (int) ($input['journal_entry_id'] ?? 0), false);
                $this->resolve(collect([$tx]), WalletTransaction::CATEGORISED, $entry, $user, $rule);

                return $entry;
            }

            $wallet = $tx->wallet;
            $entity = $wallet->entity;
            $date = $tx->occurred_at->setTimezone(config('app.timezone'))->startOfDay();
            $description = filled($input['description'] ?? null) ? (string) $input['description'] : $this->defaultDescription($tx);
            $amount = BigDecimal::of($tx->amount);
            $money = $tx->walletToken->moneyAccount;
            $feeItems = $this->feeItems($tx);
            $resolved = collect([$tx])->merge($feeItems)->unique('id');

            if ($action === 'intercompany') {
                $entry = $this->bookIntercompany($tx, $input, $user, $post, $description, $resolved);
                $this->resolve($resolved, WalletTransaction::CATEGORISED, $entry, $user, $rule);

                return $entry;
            }

            $lines = [];
            // A self-transfer moves nothing; only its fee can be booked.
            $bookAmount = $amount->isPositive() && $tx->direction !== 'self';
            if ($tx->direction === 'self' && $action !== 'fee') {
                throw new LedgerException(__('A transfer to itself moves nothing; book its network fee.'), 'action');
            }
            if ($bookAmount) {
                $rate = $this->support->rate($tx->currency_code, $entity, $date, $input['rate'] ?? null);
                $lines = match ($action) {
                    'expense' => $this->cashflow($tx, $entity, AccountType::Expense, $input, $money, $amount, $rate, $description, 'out'),
                    'income' => $this->cashflow($tx, $entity, AccountType::Revenue, $input, $money, $amount, $rate, $description, 'in'),
                    'transfer' => $this->transfer($tx, $entity, $input, $money, $amount, $rate, $description, $date, $resolved),
                    'fee' => $this->networkFee($tx, $entity, $input, $money, $amount, $rate, $description),
                    default => throw new LedgerException(__('Unknown action.'), 'action'),
                };
            } elseif ($action !== 'fee') {
                throw new LedgerException(__('Nothing moved in this transaction; book it as a network fee.'), 'action');
            }

            // Fees of every resolved item — including the sending wallet's gas
            // when a transfer is booked from the receiving side.
            array_push($lines, ...$this->feeLines($resolved->filter(fn (WalletTransaction $i) => $i->fee_amount !== null)->values(), $entity, $date));

            if (count($lines) < 2) {
                throw new LedgerException(__('Nothing to book.'), 'action');
            }

            $type = match ($action) {
                'income' => JournalType::Income,
                'transfer' => JournalType::Transfer,
                default => JournalType::Expense,
            };

            $entry = $this->ledger->createDraft($entity, $date, $description, $type, $lines, $user, [
                'source' => 'wallet',
                'wallet_transaction_ids' => $resolved->pluck('id')->values()->all(),
            ]);
            if ($post) {
                $entry = app(Approvals::class)->postOrHold($this->ledger, $entry, $user);
            }

            $this->resolve($resolved, WalletTransaction::CATEGORISED, $entry, $user, $rule);

            return $entry;
        });
    }

    /**
     * Point a crypto payout at its payroll payment entry. Only Payroll::pay
     * calls this; the inbox "link" refuses payroll entries.
     */
    public function linkForPayroll(WalletTransaction $tx, JournalEntry $entry, User $user): void
    {
        DB::transaction(function () use ($tx, $entry, $user) {
            /** @var WalletTransaction $tx */
            $tx = WalletTransaction::query()->with(['wallet.entity', 'walletToken.moneyAccount.glAccount'])->whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if ($tx->status !== WalletTransaction::PENDING) {
                throw new LedgerException(__('This transaction is already resolved. Reopen it first.'), 'action');
            }
            $this->resolve(collect([$tx]), WalletTransaction::CATEGORISED, $this->linkable($tx, $entry->id, true), $user, null);
        });
    }

    /**
     * Send an item back to the inbox. A draft it created is deleted; a
     * posted entry must be reversed first (the books keep the history).
     */
    public function reopen(WalletTransaction $tx, ?User $user, bool $fromPayroll = false): void
    {
        DB::transaction(function () use ($tx, $user, $fromPayroll) {
            /** @var WalletTransaction $tx */
            $tx = WalletTransaction::query()->with('journalEntry')->whereKey($tx->id)->lockForUpdate()->firstOrFail();
            $entry = $tx->journalEntry;
            // Only a payout the payroll run actually holds is the run's to undo.
            if (! $fromPayroll && (PayrollPayment::query()->where('wallet_transaction_id', $tx->id)->whereNull('reversed_at')->exists()
                || PayrollRefund::query()->where('wallet_transaction_id', $tx->id)->whereNull('reversed_at')->exists())) {
                throw new LedgerException(__('This transfer is a payroll payment. Reverse the payment in the payroll run.'), 'action');
            }

            $group = $entry === null
                ? collect([$tx])
                : WalletTransaction::query()->where('journal_entry_id', $entry->id)->get();

            // Entries this inbox created: the entry, its intercompany sibling
            // and a separate fee entry. Linked entries ("link") are left alone.
            $created = collect();
            if ($entry !== null && ($entry->meta['source'] ?? null) === 'wallet') {
                $created = JournalEntry::query()
                    ->where(fn ($q) => $q->whereKey($entry->id)->when($entry->group_uuid, fn ($q2, $g) => $q2->orWhere('group_uuid', $g)))
                    ->get();
                if ($feeId = $entry->meta['fee_entry_id'] ?? null) {
                    $created = $created->merge(JournalEntry::query()->whereKey($feeId)->get());
                }
            }

            foreach ($created as $e) {
                if ($e->isPosted() && ! $e->reversedBy()->exists()) {
                    throw new LedgerException(__('The entry is posted. Reverse it first, then reopen the transaction.'), 'action');
                }
            }
            foreach ($created as $e) {
                if (! $e->isPosted()) {
                    $this->ledger->deleteDraft($e, $user);
                }
            }

            WalletTransaction::query()->whereIn('id', $group->pluck('id'))->update([
                'status' => WalletTransaction::PENDING,
                // A person reopened it to book it themselves: rules must not
                // book it the same way again on the next sync.
                'manual_only' => true,
                'journal_entry_id' => null,
                'wallet_rule_id' => null,
                'resolved_by' => null,
                'resolved_at' => null,
            ]);

            activity('finance')->causedBy($user)->performedOn($tx)->event('wallet_tx_reopened')->log('wallet_tx_reopened');
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<LineInput>
     */
    private function cashflow(WalletTransaction $tx, Entity $entity, AccountType $type, array $input, MoneyAccount $money, BigDecimal $amount, BigDecimal $rate, string $description, string $expected): array
    {
        if ($tx->direction !== $expected) {
            throw new LedgerException($expected === 'out' ? __('Only outgoing transfers can be expenses.') : __('Only incoming transfers can be income.'), 'action');
        }

        $category = $this->support->category($input['category_id'] ?? 0, $entity, $type);
        $counterparty = filled($input['counterparty_id'] ?? null) ? (int) $input['counterparty_id'] : null;
        $isExpense = $type === AccountType::Expense;

        return [
            new LineInput($category, $isExpense, $tx->currency_code, $amount, $rate, $counterparty, $description),
            new LineInput($money->glAccount, ! $isExpense, $tx->currency_code, $amount, $rate, $counterparty, $description),
        ];
    }

    /**
     * A token amount paid as a fee (e.g. a wallet app's USDT fee for TRON
     * energy): booked like the chain's own fees, to Network fees.
     *
     * @param  array<string, mixed>  $input
     * @return list<LineInput>
     */
    private function networkFee(WalletTransaction $tx, Entity $entity, array $input, MoneyAccount $money, BigDecimal $amount, BigDecimal $rate, string $description): array
    {
        if ($tx->direction !== 'out') {
            throw new LedgerException(__('Only outgoing transfers can be booked as a network fee.'), 'action');
        }
        $counterparty = filled($input['counterparty_id'] ?? null) ? (int) $input['counterparty_id'] : null;

        return [
            new LineInput(ChartOfAccounts::system($entity, 'network_fees'), true, $tx->currency_code, $amount, $rate, $counterparty, $description),
            new LineInput($money->glAccount, false, $tx->currency_code, $amount, $rate, $counterparty, $description),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Collection<int, WalletTransaction>  $resolved  extended with the matching item on the other side
     * @return list<LineInput>
     */
    private function transfer(WalletTransaction $tx, Entity $entity, array $input, MoneyAccount $money, BigDecimal $amount, BigDecimal $rate, string $description, CarbonImmutable $date, Collection &$resolved): array
    {
        $other = $this->support->moneyAccount($input['money_account_id'] ?? 0, $entity, 'money_account_id');
        if ($other->id === $money->id) {
            throw new LedgerException(__('Choose two different accounts.'), 'money_account_id');
        }

        $otherAmount = $other->currency_code === $tx->currency_code && blank($input['amount_other'] ?? null)
            ? $amount
            : $this->support->positiveAmount($input['amount_other'] ?? null, 'amount_other', $other->currency_code);
        $otherRate = $other->currency_code === $tx->currency_code ? $rate : $this->support->rate($other->currency_code, $entity, $date, $input['rate_other'] ?? null, 'rate_other');

        $out = $tx->direction === 'out';
        $mine = new LineInput($money->glAccount, ! $out, $tx->currency_code, $amount, $rate, null, $description);
        $theirs = new LineInput($other->glAccount->loadMissing('entity'), $out, $other->currency_code, $otherAmount, $otherRate, null, $description);

        $lines = [$mine, $theirs];
        $sent = $this->support->functional($out ? $amount : $otherAmount, $out ? $rate : $otherRate, $entity);
        $received = $this->support->functional($out ? $otherAmount : $amount, $out ? $otherRate : $rate, $entity);
        if ($fx = $this->support->fxLine($entity, $sent->minus($received), __('Exchange difference', [], 'en'))) {
            $lines[] = $fx;
        }

        // The other side is a tracked wallet too: resolve its inbox item with this entry.
        $mirror = WalletTransaction::query()->pending()
            ->where('tx_hash', $tx->tx_hash)
            ->where('direction', $out ? 'in' : 'out')
            ->whereHas('walletToken', fn ($q) => $q->where('money_account_id', $other->id))
            ->first();
        if ($mirror !== null) {
            $resolved = $resolved->push($mirror)->merge($this->feeItems($mirror))->unique('id');
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    /**
     * @param  array<string, mixed>  $input
     * @param  Collection<int, WalletTransaction>  $resolved
     */
    private function bookIntercompany(WalletTransaction $tx, array $input, ?User $user, bool $post, string $description, Collection $resolved): JournalEntry
    {
        if ($tx->direction !== 'out') {
            throw new LedgerException(__('Record intercompany transfers from the sending wallet.'), 'action');
        }
        if ($user === null) {
            throw new LedgerException(__('Sign in to record intercompany transfers.'), 'action');
        }

        $target = MoneyAccount::query()->whereKey((int) ($input['money_account_id'] ?? 0))->first();
        if ($target === null || $target->entity_id === $tx->wallet->entity_id) {
            throw new LedgerException(__('Choose an account of another entity.'), 'money_account_id');
        }

        // The network fee is the sender's own expense: a separate entry, so
        // the pair stays a clean receivable/payable.
        $entity = $tx->wallet->entity;
        $date = $tx->occurred_at->setTimezone(config('app.timezone'))->startOfDay();
        $feeLines = $this->feeLines($this->feeItems($tx), $entity, $date);
        $feeEntry = null;
        if ($feeLines !== []) {
            $feeEntry = $this->ledger->createDraft($entity, $date, __('Network fee', [], 'en').' — '.$description, JournalType::Expense, $feeLines, $user, ['source' => 'wallet']);
            if ($post) {
                $feeEntry = app(Approvals::class)->postOrHold($this->ledger, $feeEntry, $user);
            }
        }

        try {
            [$a, $b] = $this->intercompany->handle([
                'from_entity_id' => $tx->wallet->entity_id,
                'to_entity_id' => $target->entity_id,
                'date' => $date->toDateString(),
                'from_account_id' => $tx->walletToken->money_account_id,
                'to_account_id' => $target->id,
                'amount_from' => (string) BigDecimal::of($tx->amount)->strippedOfTrailingZeros(),
                'amount_to' => $input['amount_other'] ?? null,
                'rate_from' => $input['rate'] ?? null,
                'rate_to' => $input['rate_other'] ?? null,
                'description' => $description,
            ], $user, $post, null, [
                'source' => 'wallet',
                'wallet_transaction_ids' => $resolved->pluck('id')->values()->all(),
                'fee_entry_id' => $feeEntry?->id,
            ]);
        } catch (LedgerException $e) {
            // Speak the inbox dialog's field names.
            $field = ['amount_from' => 'action', 'rate_from' => 'rate', 'amount_to' => 'amount_other', 'rate_to' => 'rate_other'][$e->field] ?? $e->field;

            throw new LedgerException($e->getMessage(), $field);
        }

        // The receiving entity's tracked wallet saw the same transfer: it is
        // the B side of this pair, not new income.
        $mirror = WalletTransaction::query()->pending()
            ->where('tx_hash', $tx->tx_hash)->where('direction', 'in')
            ->whereHas('walletToken', fn ($q) => $q->where('money_account_id', $target->id))
            ->first();
        if ($mirror !== null) {
            $this->resolve(collect([$mirror]), WalletTransaction::CATEGORISED, $b, $user, null);
        }

        return $a;
    }

    /**
     * Fee-only native items of the same transaction (and this item itself
     * when it carries a fee).
     *
     * @return Collection<int, WalletTransaction>
     */
    private function feeItems(WalletTransaction $tx): Collection
    {
        return WalletTransaction::query()
            ->where('wallet_id', $tx->wallet_id)
            ->where('tx_hash', $tx->tx_hash)
            ->whereNotNull('fee_amount')
            ->where(fn ($q) => $q->where('status', WalletTransaction::PENDING)->orWhereKey($tx->id))
            ->with('walletToken.moneyAccount.glAccount')
            ->get();
    }

    /**
     * @param  Collection<int, WalletTransaction>  $items
     * @return list<LineInput>
     */
    private function feeLines(Collection $items, Entity $entity, CarbonImmutable $date): array
    {
        $lines = [];
        foreach ($items as $item) {
            $fee = BigDecimal::of((string) $item->fee_amount);
            if (! $fee->isPositive()) {
                continue;
            }

            $native = $item->walletToken;
            $rate = $this->support->rate((string) $item->fee_currency, $entity, $date, null, 'rate');
            $description = __('Network fee', [], 'en');

            $lines[] = new LineInput(ChartOfAccounts::system($entity, 'network_fees'), true, (string) $item->fee_currency, $fee, $rate, null, $description);
            $lines[] = new LineInput($native->moneyAccount->glAccount, false, (string) $item->fee_currency, $fee, $rate, null, $description);
        }

        return $lines;
    }

    /**
     * Entries the user may link this transfer to (the inbox picker): of the
     * wallet's entity, posted or draft, not reversed, not payroll, moving
     * exactly this amount through this wallet and not claimed by another of
     * its transfers. Closest dates first.
     *
     * @return Collection<int, JournalEntry>
     */
    public function linkCandidates(WalletTransaction $tx, int $limit = 50): Collection
    {
        $tx->loadMissing(['wallet', 'walletToken.moneyAccount']);
        $glId = $tx->walletToken->moneyAccount->gl_account_id;
        $day = $tx->occurred_at->setTimezone(config('app.timezone'))->startOfDay();

        return JournalEntry::query()
            ->where('entity_id', $tx->wallet->entity_id)
            ->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')
            ->where(fn ($q) => $q->whereNull('meta->source')->orWhere('meta->source', '!=', 'payroll'))
            ->whereHas('lines', fn ($q) => $q->where('gl_account_id', $glId))
            ->whereDoesntHave('walletTransactions', fn ($q) => $q->whereKeyNot($tx->id)
                ->whereHas('walletToken', fn ($t) => $t->where('money_account_id', $tx->walletToken->money_account_id)))
            ->with('lines')
            ->get()
            ->filter(fn (JournalEntry $e) => $this->moves($tx, $e))
            ->sortBy(fn (JournalEntry $e) => [abs($e->date->diffInDays($day)), -$e->id])
            ->take($limit)
            ->values();
    }

    /** Does the entry move exactly this transfer's amount through its wallet? */
    private function moves(WalletTransaction $tx, JournalEntry $entry): bool
    {
        try {
            $this->checkMoves($tx, $entry);

            return true;
        } catch (LedgerException) {
            return false;
        }
    }

    private function checkMoves(WalletTransaction $tx, JournalEntry $entry): void
    {
        $glId = $tx->walletToken->moneyAccount->gl_account_id;
        $lines = $entry->relationLoaded('lines')
            ? $entry->lines->where('gl_account_id', $glId)
            : $entry->lines()->where('gl_account_id', $glId)->get();
        if ($lines->isEmpty()) {
            throw new LedgerException(__('That entry does not touch this wallet.'), 'journal_entry_id');
        }

        // Net movement of the wallet in its own currency (debit = in).
        $net = $lines->reduce(fn (BigDecimal $c, JournalLine $l) => BigDecimal::of($l->debit)->isPositive() ? $c->plus(BigDecimal::of($l->amount)) : $c->minus(BigDecimal::of($l->amount)), BigDecimal::zero());
        $amount = BigDecimal::of($tx->amount);
        $withFee = $tx->fee_amount !== null && $tx->fee_currency === $tx->currency_code ? $amount->plus(BigDecimal::of((string) $tx->fee_amount)) : $amount;
        $expected = $tx->direction === 'in' ? [$amount] : [$amount->negated(), $withFee->negated()];
        if (! collect($expected)->contains(fn (BigDecimal $x) => $x->isEqualTo($net))) {
            throw new LedgerException(__('That entry moves :entry :currency through this wallet; the transfer is :amount :currency.', [
                'entry' => (string) $net->strippedOfTrailingZeros(),
                'amount' => (string) ($tx->direction === 'in' ? $amount : $amount->negated())->strippedOfTrailingZeros(),
                'currency' => $tx->currency_code,
            ]), 'journal_entry_id');
        }
    }

    /**
     * An entry this item may point at: posted, not reversed, of this entity,
     * moving the same amount through this wallet in the same direction, and
     * not already claimed by another item of this wallet.
     */
    private function linkable(WalletTransaction $tx, int $entryId, bool $forPayroll): JournalEntry
    {
        $entry = JournalEntry::query()->whereKey($entryId)->where('entity_id', $tx->wallet->entity_id)->lockForUpdate()->first();

        if ($entry === null || ! $entry->isPosted() || $entry->reversal_of_id !== null || $entry->reversedBy()->exists()) {
            throw new LedgerException(__('Choose a posted, not reversed entry of this entity.'), 'journal_entry_id');
        }
        if (! $forPayroll && ($entry->meta['source'] ?? null) === 'payroll') {
            throw new LedgerException(__('This is a payroll payment. Match the transfer in the payroll run instead.'), 'journal_entry_id');
        }
        $this->checkMoves($tx, $entry);

        $taken = WalletTransaction::query()->where('journal_entry_id', $entry->id)->whereKeyNot($tx->id)
            ->whereHas('walletToken', fn ($q) => $q->where('money_account_id', $tx->walletToken->money_account_id))->exists();
        if ($taken) {
            throw new LedgerException(__('Another transfer of this wallet is already linked to this entry.'), 'journal_entry_id');
        }

        return $entry;
    }

    /**
     * @param  Collection<int, WalletTransaction>  $items
     */
    private function resolve(Collection $items, string $status, ?JournalEntry $entry, ?User $user, ?WalletRule $rule): void
    {
        WalletTransaction::query()->whereIn('id', $items->pluck('id'))->update([
            'status' => $status,
            'journal_entry_id' => $entry?->id,
            'wallet_rule_id' => $rule?->id,
            'resolved_by' => $user?->id,
            'resolved_at' => now(),
        ]);
    }

    private function defaultDescription(WalletTransaction $tx): string
    {
        $short = fn (string $a) => strlen($a) > 12 ? substr($a, 0, 6).'…'.substr($a, -4) : $a;
        $amount = (string) BigDecimal::of($tx->amount)->strippedOfTrailingZeros();

        return match ($tx->direction) {
            'in' => "{$amount} {$tx->currency_code} from {$short($tx->from_address)}",
            'out' => BigDecimal::of($tx->amount)->isZero() ? "Network fee {$short($tx->tx_hash)}" : "{$amount} {$tx->currency_code} to {$short($tx->to_address)}",
            default => "{$amount} {$tx->currency_code} self-transfer",
        };
    }
}
