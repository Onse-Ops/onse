<?php

namespace App\Http\Controllers\Finance\Wallets;

use App\Audit\Audit;
use App\Crypto\ChainClients;
use App\Crypto\CreateWallet;
use App\Crypto\MoveWallet;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Jobs\SyncWalletJob;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordOpeningBalance;
use App\Ledger\Reports\Balances;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use App\Support\CurrentEntity;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WalletController extends Controller
{
    public function index(Request $request, Balances $balances): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::WalletsView), 403);

        $current = CurrentEntity::get($request);
        $reporting = Settings::reportingCurrency();

        $wallets = Wallet::query()
            ->with(['entity:id,code,name', 'tokens.moneyAccount.entity'])
            ->withCount(['transactions as pending_count' => fn ($q) => $q->where('status', WalletTransaction::PENDING)])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::WalletsView)->select('id'))
            ->when($current && $user->can(Permission::WalletsView->value, $current), fn ($q) => $q->where('entity_id', $current->id))
            ->orderBy('entity_id')->orderBy('label')
            ->get();

        $accounts = collect($wallets->flatMap(fn (Wallet $w) => $w->tokens->map(fn (WalletToken $t) => $t->moneyAccount))->values()->all());
        $sums = $balances->forAccounts($accounts, CarbonImmutable::today(), $reporting);
        $inbox = $this->pendingNet(array_values($wallets->flatMap(fn (Wallet $w) => $w->tokens)->all()));

        return Inertia::render('finance/wallets/index', [
            'wallets' => $wallets->map(fn (Wallet $w) => [
                'id' => $w->id,
                'label' => $w->label,
                'chain' => $w->chain,
                'chainName' => $w->chainConfig()['name'] ?? $w->chain,
                'address' => $w->address,
                'explorerUrl' => $w->explorerUrl(),
                'custodian' => $w->custodian,
                'entity' => ['id' => $w->entity->id, 'code' => $w->entity->code],
                'isActive' => $w->is_active,
                'syncFrom' => $w->sync_from->toDateString(),
                'lastSyncedAt' => $w->last_synced_at?->toIso8601String(),
                'lastSyncError' => $w->last_sync_error,
                // A job that died without clearing the flag stops showing after a while.
                'syncing' => $w->sync_requested_at !== null && $w->sync_requested_at->gt(now()->subMinutes(15)),
                'pendingCount' => $w->pending_count,
                'canManage' => $user->can(Permission::WalletsManage->value, $w->entity_id),
                'tokens' => $w->tokens->map(function (WalletToken $t) use ($sums, $inbox) {
                    $books = $sums[$t->money_account_id]['native'] ?? '0';
                    $chain = $t->onchain_balance;
                    $difference = $chain === null ? null : (string) BigDecimal::of($chain)->minus($books)->strippedOfTrailingZeros();
                    $pending = $inbox[$t->id] ?? BigDecimal::zero();

                    return [
                        'id' => $t->id,
                        'token' => $t->token,
                        'currency' => $t->currency_code,
                        'moneyAccountId' => $t->money_account_id,
                        'glAccountId' => $t->moneyAccount->gl_account_id,
                        'books' => $books,
                        'onchain' => $chain === null ? null : (string) BigDecimal::of($chain)->strippedOfTrailingZeros(),
                        'difference' => $difference,
                        'reconciled' => $difference !== null && BigDecimal::of($difference)->isZero(),
                        // Net of transfers still in the inbox, and what remains
                        // unexplained once they are booked (funds held before
                        // the start date, or a transfer the sync never saw).
                        'inbox' => (string) $pending->strippedOfTrailingZeros(),
                        'unexplained' => $difference === null ? null : (string) BigDecimal::of($difference)->minus($pending)->strippedOfTrailingZeros(),
                        'reporting' => $sums[$t->money_account_id]['reporting'] ?? null,
                        'checkedAt' => $t->balance_checked_at?->toIso8601String(),
                    ];
                })->values(),
            ])->values(),
            'reportingCurrency' => $reporting,
            'canCreate' => $user->access()->canAnywhere(Permission::WalletsManage),
            'providers' => [
                'etherscan' => filled(config('crypto.providers.etherscan.key')),
                'trongrid' => filled(config('crypto.providers.trongrid.key')),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::WalletsManage), 403);

        return Inertia::render('finance/wallets/form', [
            'wallet' => null,
            'defaults' => ['entityId' => CurrentEntity::id($request), 'syncFrom' => now()->startOfMonth()->toDateString()],
            ...$this->formOptions($request->user()),
        ]);
    }

    public function store(Request $request, CreateWallet $create): RedirectResponse
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'chain' => ['required', Rule::in(array_keys(ChainClients::chains()))],
            'address' => ['required', 'string', 'max:64'],
            'label' => ['required', 'string', 'max:80'],
            'custodian' => ['required', Rule::in(['self', 'exchange', 'multisig'])],
            'sync_from' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'tokens' => ['array'],
            'tokens.*' => ['string'],
        ]);
        $entity = Entity::query()->whereKey($data['entity_id'])->firstOrFail();
        Gate::authorize(Permission::WalletsManage->value, $entity);

        try {
            $wallet = $create->handle($entity, $data['chain'], $data['address'], $data['label'], $data['custodian'], CarbonImmutable::parse($data['sync_from']), array_values($data['tokens'] ?? []), $request->user());
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Wallet added. Sync it to import transfers.')]);

        return to_route('finance.wallets.index', ['highlight' => $wallet->id]);
    }

    public function edit(Request $request, Wallet $wallet, MoveWallet $move): Response
    {
        Gate::authorize(Permission::WalletsManage->value, $wallet->entity_id);

        return Inertia::render('finance/wallets/form', [
            'wallet' => [
                'id' => $wallet->id,
                'entityId' => $wallet->entity_id,
                'chain' => $wallet->chain,
                'address' => $wallet->address,
                'label' => $wallet->label,
                'custodian' => $wallet->custodian,
                'syncFrom' => $wallet->sync_from->toDateString(),
                'isActive' => $wallet->is_active,
                'tokens' => $wallet->tokens()->pluck('token'),
            ],
            'defaults' => ['entityId' => $wallet->entity_id, 'syncFrom' => $wallet->sync_from->toDateString()],
            'moveBlocker' => $move->blocker($wallet),
            ...$this->formOptions($request->user(), $wallet->entity_id),
        ]);
    }

    /** Move a wallet added under the wrong entity (only before anything is booked). */
    public function move(Request $request, Wallet $wallet, MoveWallet $move): RedirectResponse
    {
        Gate::authorize(Permission::WalletsManage->value, $wallet->entity_id);
        $data = $request->validate(['entity_id' => ['required', 'integer', 'exists:entities,id']]);
        $target = Entity::query()->whereKey($data['entity_id'])->firstOrFail();
        Gate::authorize(Permission::WalletsManage->value, $target);

        try {
            $move->handle($wallet, $target, $request->user());
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Wallet moved to :entity.', ['entity' => $target->code])]);

        return to_route('finance.wallets.index', ['highlight' => $wallet->id]);
    }

    public function update(Request $request, Wallet $wallet, CreateWallet $create): RedirectResponse
    {
        Gate::authorize(Permission::WalletsManage->value, $wallet->entity_id);

        // Chain, address and entity are fixed: imported history depends on them.
        // The start date may only move earlier (to import older history).
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'custodian' => ['required', Rule::in(['self', 'exchange', 'multisig'])],
            'is_active' => ['required', 'boolean'],
            'sync_from' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.$wallet->sync_from->toDateString()],
            'tokens' => ['array'],
            'tokens.*' => ['string'],
        ]);

        DB::transaction(function () use ($wallet, $data, $create) {
            $oldLabel = $wallet->label;
            $wallet->update(['label' => $data['label'], 'custodian' => $data['custodian'], 'is_active' => $data['is_active']]);
            if ($wallet->label !== $oldLabel) {
                $this->renameAccounts($wallet, $oldLabel);
            }

            if (isset($data['sync_from']) && $data['sync_from'] < $wallet->sync_from->toDateString()) {
                $this->startEarlier($wallet, CarbonImmutable::parse($data['sync_from']));
            }

            $create->addTokens($wallet, array_values($data['tokens'] ?? []));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Wallet saved.')]);

        return to_route('finance.wallets.index');
    }

    /**
     * Its accounts are named "{label} · USDC (Ethereum)": they follow a new
     * label, unless someone gave one of them another name.
     */
    private function renameAccounts(Wallet $wallet, string $oldLabel): void
    {
        $prefix = $oldLabel.' · ';
        foreach ($wallet->tokens()->with('moneyAccount')->get() as $token) {
            $money = $token->moneyAccount;
            if ($money !== null && str_starts_with($money->name, $prefix)) {
                $money->rename($wallet->label.' · '.substr($money->name, strlen($prefix)));
            }
        }
    }

    /**
     * Queue a sync now. A chain provider can take a while (paging, rate
     * limits), so the page doesn't wait: the wallet shows as syncing and
     * the page refreshes itself until the job is done.
     */
    public function sync(Wallet $wallet): RedirectResponse
    {
        Gate::authorize(Permission::WalletsManage->value, $wallet->entity_id);

        $wallet->forceFill(['sync_requested_at' => now()])->save();
        SyncWalletJob::dispatch($wallet);   // unique per wallet: joins a sync already queued
        Audit::log('wallet_sync_requested', $wallet);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sync started. The wallet updates here when it is done.')]);

        return back();
    }

    /**
     * Book what the wallet held before tracking started, as an opening
     * balance on the day before `sync_from`.
     *
     * The opening is derived from the chain, not from today's book balance:
     * on-chain balance now − net of every imported movement since sync_from
     * (pending, booked or ignored) − anything already booked before that
     * day. So pending inbox items are not counted twice once categorised.
     */
    public function bookOpening(Request $request, Wallet $wallet, WalletToken $token, Balances $balances, RecordOpeningBalance $opening): RedirectResponse
    {
        Gate::authorize(Permission::WalletsManage->value, $wallet->entity_id);
        Gate::authorize(Permission::FinancePost->value, $wallet->entity_id);
        abort_unless($token->wallet_id === $wallet->id, 404);

        if ($token->onchain_balance === null) {
            throw (new LedgerException(__('Sync the wallet first.')))->toValidation();
        }

        $money = $token->moneyAccount()->with('entity', 'glAccount')->firstOrFail();
        $openingDay = $wallet->sync_from->subDay();
        $bookedBefore = $balances->forAccounts(collect([$money]), $openingDay, $money->currency_code)[$money->id]['native'] ?? '0';

        $imported = BigDecimal::zero();
        foreach (WalletTransaction::query()->where('wallet_token_id', $token->id)->get() as $item) {
            $amount = BigDecimal::of($item->amount);
            $imported = match ($item->direction) {
                'in' => $imported->plus($amount),
                'out' => $imported->minus($amount),
                default => $imported,
            };
            if ($item->fee_amount !== null && $item->fee_currency === $token->currency_code) {
                $imported = $imported->minus($item->fee_amount);
            }
        }

        $difference = BigDecimal::of($token->onchain_balance)->minus($imported)->minus($bookedBefore);

        if ($difference->isZero()) {
            return back();
        }

        $data = $request->validate(['rate' => ['nullable']]);

        try {
            $opening->handle($money, $difference, $openingDay, $data['rate'] ?? null, $request->user());
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Opening balance booked.')]);

        return back();
    }

    /**
     * Import older history: move the start date back and rewind every asset's
     * cursor so the next sync reads from the new date (already imported
     * transfers are skipped). Refused while an opening balance is booked: it
     * covers the period that would now be imported, so it would count twice.
     */
    private function startEarlier(Wallet $wallet, CarbonImmutable $from): void
    {
        $glIds = MoneyAccount::query()->whereIn('id', $wallet->tokens()->pluck('money_account_id'))->pluck('gl_account_id');
        $openings = JournalEntry::query()->where('type', JournalType::OpeningBalance)
            ->whereHas('lines', fn ($q) => $q->whereIn('gl_account_id', $glIds));
        $unreversed = (clone $openings)->whereNotIn('id', JournalEntry::query()->whereNotNull('reversal_of_id')->select('reversal_of_id'))->exists();

        if ($unreversed) {
            throw ValidationException::withMessages(['sync_from' => __('This wallet has an opening balance booked. Delete or reverse it before importing earlier history; book it again afterwards if needed.')]);
        }

        $wallet->forceFill(['sync_from' => $from->toDateString()])->save();
        $wallet->tokens()->update(['cursor' => null]);

        activity('finance')->performedOn($wallet)->event('wallet_start_moved')
            ->withProperties(['sync_from' => $from->toDateString()])->log('wallet_start_moved');
    }

    /**
     * Net movement (in − out − own fees) of each asset's transfers still waiting
     * in the inbox: they are on-chain but not yet in the books.
     *
     * @param  list<WalletToken>  $tokens
     * @return array<int, BigDecimal> token id => net
     */
    private function pendingNet(array $tokens): array
    {
        $byId = collect($tokens)->keyBy('id');
        $net = [];
        WalletTransaction::query()->whereIn('wallet_token_id', $byId->keys())->where('status', WalletTransaction::PENDING)
            ->get(['wallet_token_id', 'direction', 'amount', 'fee_amount', 'fee_currency'])
            ->each(function (WalletTransaction $tx) use (&$net, $byId) {
                $amount = BigDecimal::of($tx->amount);
                $sum = ($net[$tx->wallet_token_id] ?? BigDecimal::zero())->plus(match ($tx->direction) {
                    'in' => $amount,
                    'out' => $amount->negated(),
                    default => BigDecimal::zero(),
                });
                if ($tx->fee_amount !== null && $tx->fee_currency === $byId[$tx->wallet_token_id]->currency_code) {
                    $sum = $sum->minus($tx->fee_amount);
                }
                $net[$tx->wallet_token_id] = $sum;
            });

        return $net;
    }

    /** @return array<string, mixed> */
    private function formOptions(User $user, ?int $keep = null): array
    {
        return [
            'entities' => Entity::query()->accessibleBy($user, Permission::WalletsManage)->selectable($keep)->orderBy('code')->get(['id', 'code', 'name']),
            'chains' => collect(ChainClients::chains())->map(fn (array $c, string $key) => [
                'key' => $key,
                'name' => $c['name'],
                'family' => $c['family'],
                'native' => $c['native']['currency'],
                'tokens' => array_keys($c['tokens'] ?? []),
            ])->values(),
        ];
    }
}
