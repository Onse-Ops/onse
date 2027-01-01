<?php

namespace App\Http\Controllers\Finance\Wallets;

use App\Commitments\InboxPayment;
use App\Crypto\CategoriseTransaction;
use App\Crypto\Dust;
use App\Enums\AccountType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Support\CurrentEntity;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The wallet inbox: categorise imported on-chain transfers.
 */
class WalletInboxController extends Controller
{
    private const SORTS = ['newest', 'oldest', 'largest', 'smallest'];

    public function index(Request $request, Dust $dust): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::WalletsView), 403);

        $visible = Entity::query()->accessibleBy($user, Permission::WalletsView)->pluck('id');
        $status = in_array($request->query('status'), ['pending', 'categorised', 'ignored'], true) ? $request->query('status') : 'pending';
        $walletId = $request->integer('wallet') ?: null;
        $sort = in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : 'newest';
        $currency = is_string($request->query('currency')) && $request->query('currency') !== '' ? mb_strtoupper($request->query('currency')) : null;

        $items = $this->inView($request, Permission::WalletsView)
            ->with(['wallet:id,label,chain,address,entity_id', 'wallet.entity:id,code', 'journalEntry:id,number,status', 'rule:id,name'])
            ->where('status', $status)
            ->when($currency, fn ($q, $c) => $q->where('currency_code', $c))
            ->tap(fn ($q) => match ($sort) {
                'oldest' => $q->orderBy('occurred_at')->orderBy('id'),
                // Amounts are stored unsigned (direction apart): sorts by size.
                'largest' => $q->orderByDesc('amount')->orderByDesc('occurred_at')->orderBy('id'),
                'smallest' => $q->orderBy('amount')->orderByDesc('occurred_at')->orderBy('id'),
                default => $q->orderByDesc('occurred_at')->orderBy('id'),
            })
            ->paginate(50)
            ->withQueryString();
        // What a transfer pays is finance's to see.
        $payments = $user->access()->canAnywhere(Permission::FinancePost) ? InboxPayment::forLines('wallet_transaction_id', $items->pluck('id')->all()) : [];
        $items = $items->through(fn (WalletTransaction $tx) => [
            'id' => $tx->id,
            'wallet' => ['id' => $tx->wallet->id, 'label' => $tx->wallet->label, 'entityId' => $tx->wallet->entity_id, 'entity' => $tx->wallet->entity->code, 'chain' => $tx->wallet->chain],
            'hash' => $tx->tx_hash,
            'explorerUrl' => $tx->wallet->explorerTxUrl($tx->tx_hash),
            'occurredAt' => $tx->occurred_at->toIso8601String(),
            'direction' => $tx->direction,
            'counterparty' => $tx->counterpartyAddress(),
            'amount' => (string) BigDecimal::of($tx->amount)->strippedOfTrailingZeros(),
            'currency' => $tx->currency_code,
            'fee' => $tx->fee_amount !== null ? (string) BigDecimal::of($tx->fee_amount)->strippedOfTrailingZeros() : null,
            'feeCurrency' => $tx->fee_currency,
            'feeOnly' => BigDecimal::of($tx->amount)->isZero(),
            'smallFee' => $tx->looksLikeFee(),
            'dust' => $tx->status === WalletTransaction::PENDING && $dust->is($tx),
            'status' => $tx->status,
            'payment' => $user->can(Permission::FinancePost->value, $tx->wallet->entity_id) ? ($payments[$tx->id] ?? null) : null,
            'entry' => $tx->journalEntry ? ['id' => $tx->journalEntry->id, 'number' => $tx->journalEntry->number, 'status' => $tx->journalEntry->status->value] : null,
            'rule' => $tx->rule?->name,
            'canResolve' => $user->can(Permission::WalletsManage->value, $tx->wallet->entity_id) && $user->can(Permission::FinancePost->value, $tx->wallet->entity_id),
        ]);

        $postable = Entity::query()->accessibleBy($user, Permission::FinancePost)->get()->map(fn (Entity $e) => $e->id)->values();

        return Inertia::render('finance/wallets/inbox', [
            'items' => $items,
            'filters' => ['status' => $status, 'wallet' => $walletId, 'sort' => $sort, 'currency' => $currency],
            // Pending dust this user may ignore, in the current view (entity, wallet).
            'dustCount' => $status === 'pending' ? $this->inView($request, Permission::WalletsManage, Permission::FinancePost)->pending()->tap(fn ($q) => $dust->scope($q))->count() : 0,
            'currencies' => WalletTransaction::query()->whereHas('wallet', fn ($q) => $q->whereIn('entity_id', $visible))
                ->distinct()->orderBy('currency_code')->pluck('currency_code'),
            'wallets' => Wallet::query()->whereIn('entity_id', $visible)->orderBy('label')->get(['id', 'label', 'chain']),
            'options' => [
                'expenseCategories' => $this->categories(array_values($postable->all()), AccountType::Expense),
                'incomeCategories' => $this->categories(array_values($postable->all()), AccountType::Revenue),
                'counterparties' => Counterparty::query()->active()->orderBy('name')->get(['id', 'name']),
                'moneyAccounts' => MoneyAccount::query()->active()->with('entity:id,code')->whereIn('entity_id', $postable)->orderBy('name')->get()
                    ->map(fn (MoneyAccount $m) => ['id' => $m->id, 'entityId' => $m->entity_id, 'entity' => $m->entity->code, 'name' => $m->name, 'currency' => $m->currency_code])->values(),
            ],
        ]);
    }

    public function categorise(Request $request, WalletTransaction $transaction, CategoriseTransaction $categorise): RedirectResponse
    {
        $this->authorizeResolve($request->user(), $transaction);

        $data = $request->validate([
            'action' => ['required', Rule::in(CategoriseTransaction::ACTIONS)],
            'category_id' => ['nullable', 'integer'],
            'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'money_account_id' => ['nullable', 'integer'],
            'journal_entry_id' => ['nullable', 'integer'],
            'amount_other' => ['nullable'],
            'rate' => ['nullable'],
            'rate_other' => ['nullable'],
            'description' => ['nullable', 'string', 'max:500'],
            'post' => ['sometimes', 'boolean'],
        ]);

        if ($data['action'] === 'intercompany') {
            $target = MoneyAccount::query()->whereKey((int) ($data['money_account_id'] ?? 0))->first();
            abort_unless($target && $request->user()->can(Permission::FinancePost->value, $target->entity_id), 403);
        }

        try {
            $categorise->handle($transaction, $data['action'], $data, $request->user(), $request->boolean('post', true));
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['action'] === 'ignore' ? __('Ignored.') : __('Booked.')]);

        return back();
    }

    /**
     * Entries this transfer can be linked to ("Already booked"), for the picker.
     */
    public function linkCandidates(Request $request, WalletTransaction $transaction, CategoriseTransaction $categorise): JsonResponse
    {
        $this->authorizeResolve($request->user(), $transaction);

        return response()->json($categorise->linkCandidates($transaction)->map(fn (JournalEntry $e) => [
            'id' => $e->id,
            'number' => $e->number,
            'date' => $e->date->toDateString(),
            'description' => $e->description,
            'type' => $e->type->label(),
            'draft' => ! $e->isPosted(),
        ])->values());
    }

    public function reopen(Request $request, WalletTransaction $transaction, CategoriseTransaction $categorise): RedirectResponse
    {
        $this->authorizeResolve($request->user(), $transaction);

        try {
            $categorise->reopen($transaction, $request->user());
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        return back();
    }

    /**
     * Ignore several items, or book all selected fee-only items as fees.
     */
    public function bulk(Request $request, CategoriseTransaction $categorise, Dust $dust): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['ignore', 'fee', 'dust'])],
            'ids' => ['required_unless:action,dust', 'array', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        // "dust": every pending dust item in the current view (entity, wallet).
        $items = $data['action'] === 'dust'
            ? $this->inView($request, Permission::WalletsManage, Permission::FinancePost)->with('wallet')->pending()->tap(fn ($q) => $dust->scope($q))->get()
            : WalletTransaction::query()->with('wallet')->whereIn('id', $data['ids'])->pending()->get();

        $done = 0;
        $failed = [];
        foreach ($items as $tx) {
            $this->authorizeResolve($request->user(), $tx);
            // Fee-only items, and small outgoing stablecoin amounts paid as a fee.
            if ($data['action'] === 'fee' && ! BigDecimal::of($tx->amount)->isZero() && ! $tx->looksLikeFee()) {
                continue;
            }
            try {
                $categorise->handle($tx, $data['action'] === 'dust' ? 'ignore' : $data['action'], [], $request->user(), post: true);
                $done++;
            } catch (LedgerException $e) {
                $failed[] = $e->getMessage();
            }
        }

        Inertia::flash('toast', $failed === []
            ? ['type' => 'success', 'message' => __(':n items done.', ['n' => $done])]
            : ['type' => 'warning', 'message' => __(':n items done; :m failed: :reason', ['n' => $done, 'm' => count($failed), 'reason' => $failed[0]])]);

        return back();
    }

    /**
     * Items of wallets in entities where the user holds every one of
     * $permissions, narrowed to the entity switcher and the ?wallet filter
     * like the list.
     *
     * @return Builder<WalletTransaction>
     */
    private function inView(Request $request, Permission ...$permissions): Builder
    {
        /** @var User $user */
        $user = $request->user();
        $entities = collect($permissions)
            ->map(fn (Permission $p) => Entity::query()->accessibleBy($user, $p)->pluck('id'))
            ->reduce(fn ($carry, $ids) => $carry === null ? $ids : $carry->intersect($ids));
        $current = CurrentEntity::get($request);

        return WalletTransaction::query()
            ->whereHas('wallet', fn ($q) => $q->whereIn('entity_id', $entities)
                ->when($current && $entities->contains($current->id), fn ($q2) => $q2->where('entity_id', $current->id)))
            ->when($request->integer('wallet') ?: null, fn ($q, $id) => $q->where('wallet_id', $id));
    }

    private function authorizeResolve(User $user, WalletTransaction $tx): void
    {
        $entityId = $tx->wallet()->value('entity_id');
        Gate::forUser($user)->authorize(Permission::WalletsManage->value, $entityId);
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $entityId);
    }

    /**
     * @param  list<int>  $entityIds
     * @return list<array{id: int, entityId: int, label: string, type: string}>
     */
    private function categories(array $entityIds, AccountType $type): array
    {
        return array_values(GlAccount::query()->categories($type)->whereIn('entity_id', $entityIds)->offered()->orderedForPicker()->get()
            ->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'label' => $a->label(), 'type' => $a->type->value])->all());
    }
}
