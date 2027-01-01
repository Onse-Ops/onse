<?php

namespace App\Http\Controllers\Finance;

use App\Audit\Audit;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Approvals;
use App\Ledger\EntryAttachments;
use App\Ledger\EntryChanges;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Rules\PostingRules;
use App\Ledger\Rules\RuleStarters;
use App\Models\Attachment;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\JournalEntryDescriptionChange;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\PostingRule;
use App\Models\PostingRuleVersion;
use App\Models\User;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use App\Support\CurrentEntity;
use App\Support\Like;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionController extends Controller
{
    /**
     * The main line's own amount when it differs from the functional currency.
     *
     * @return array{amount: string, currency: string}|null
     */
    private function originalAmount(JournalEntry $entry): ?array
    {
        $main = $entry->lines->sortByDesc(fn ($l) => BigDecimal::of($l->debit))->first();
        if ($main === null || $main->currency_code === $entry->entity->functional_currency) {
            return null;
        }

        return ['amount' => Money::str($entry->debitedIn($main->currency_code)), 'currency' => $main->currency_code];
    }

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $visible = $user->access()->entityIdsWith(Permission::FinanceView);
        $current = CurrentEntity::get($request);
        $entityId = $request->integer('entity') ?: ($current?->id);
        if ($entityId && ! $user->can(Permission::FinanceView->value, $entityId)) {
            $entityId = null;
        }

        $filters = [
            'entity' => $entityId,
            'status' => JournalStatus::tryFrom((string) $request->query('status'))?->value,
            'type' => JournalType::tryFrom((string) $request->query('type'))?->value,
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
            'search' => trim((string) $request->query('search', '')),
            'account' => $request->integer('account') ?: null,
            // Reversed entries and their reversals cancel out: hidden unless asked for.
            'corrections' => $request->boolean('corrections'),
        ];

        $entries = JournalEntry::query()
            ->with(['entity:id,code,functional_currency', 'lines:id,journal_entry_id,line_no,debit,amount,currency_code'])
            ->withSum('lines as total', 'debit')
            ->withExists('reversedBy as is_reversed')
            ->when($visible !== null, fn ($q) => $q->whereIn('entity_id', $visible))
            ->when(! $filters['corrections'], fn ($q) => $q->whereNull('reversal_of_id')->whereDoesntHave('reversedBy'))
            ->when($filters['entity'], fn ($q, $id) => $q->where('entity_id', $id))
            ->when($filters['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($filters['type'], fn ($q, $t) => $q->where('type', $t))
            ->when($filters['from'], fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($filters['to'], fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($filters['account'], fn ($q, $a) => $q->whereHas('lines', fn ($l) => $l->where('gl_account_id', $a)))
            ->when($filters['search'] !== '', function ($q) use ($filters) {
                $q->where(function ($w) use ($filters) {
                    Like::orWhereContains($w, 'description', $filters['search']);
                    Like::orWhereContains($w, 'number', $filters['search']);
                });
            })
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (JournalEntry $e) => [
                'id' => $e->id,
                'number' => $e->number,
                'date' => $e->date->toDateString(),
                'description' => $e->description,
                'type' => $e->type->value,
                'typeLabel' => $e->type->label(),
                'status' => $e->status->value,
                'entity' => $e->entity->code,
                'total' => Money::str(BigDecimal::of((string) ($e->total ?? 0))),
                'currency' => $e->entity->functional_currency,
                // What was actually paid or received, when it was in another
                // currency (e.g. 8 400 USD booked as 7 727.69 EUR).
                'original' => $this->originalAmount($e),
                'isIntercompany' => $e->group_uuid !== null,
                'isReversed' => (bool) $e->getAttribute('is_reversed'),
                'isReversal' => $e->reversal_of_id !== null,
            ]);

        return Inertia::render('finance/transactions/index', [
            'entries' => $entries,
            'filters' => $filters,
            'entities' => Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get(['id', 'code', 'name']),
            'types' => JournalType::options(),
            'rules' => PostingRules::usableBy($user)->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinancePost)->select('id'))
                ->when($filters['entity'], fn ($q, $id) => $q->where('entity_id', $id))->with('entity:id,code')->get()
                ->map(fn (PostingRule $r) => ['id' => $r->id, 'name' => $r->name, 'entity' => $r->entity->code])->values(),
            'canPost' => $user->access()->canAnywhere(Permission::FinancePost),
            'canManual' => $user->access()->canAnywhere(Permission::FinanceJournalManual),
        ]);
    }

    public function show(Request $request, JournalEntry $entry): Response
    {
        Gate::authorize(Permission::FinanceView->value, $entry->entity_id);

        /** @var User $user */
        $user = $request->user();
        $entry->load(['entity', 'lines.account', 'lines.counterparty', 'creator:id,name', 'poster:id,name', 'reversalOf:id,number', 'reversedBy:id,number,reversal_of_id', 'attachments.uploader:id,name', 'descriptionChanges' => fn ($q) => $q->with('changer:id,name')->orderByDesc('id')]);
        $sibling = $entry->sibling();
        $canPost = $user->can(Permission::FinancePost->value, $entry->entity_id)
            && ($entry->type !== JournalType::Manual || $user->can(Permission::FinanceJournalManual->value, $entry->entity_id))
            && ($sibling === null || $user->can(Permission::FinancePost->value, $sibling->entity_id));

        // An intercompany pair is held as a whole: the receiving side follows the sender.
        $approvals = app(Approvals::class);
        $held = collect([$entry, $sibling])->filter()->first(fn (JournalEntry $e) => $approvals->needsApproval($e));
        $needsApproval = ! $entry->isPosted() && $held !== null;

        return Inertia::render('finance/transactions/show', [
            'needsApproval' => $needsApproval,
            'rule' => $this->rule($entry),
            'onchain' => $user->can(Permission::WalletsView->value, $entry->entity_id) ? $this->onchain($entry) : null,
            'entry' => [
                'id' => $entry->id,
                'number' => $entry->number,
                'date' => $entry->date->toDateString(),
                'description' => $entry->description,
                'type' => $entry->type->value,
                'typeLabel' => $entry->type->label(),
                'status' => $entry->status->value,
                'statusLabel' => $entry->status->label(),
                'entity' => ['id' => $entry->entity->id, 'code' => $entry->entity->code, 'name' => $entry->entity->name, 'currency' => $entry->entity->functional_currency],
                'createdBy' => $entry->creator?->name,
                'createdAt' => $entry->created_at?->toIso8601String(),
                'postedBy' => $entry->poster?->name,
                'postedAt' => $entry->posted_at?->toIso8601String(),
                'reversalOf' => $entry->reversalOf ? ['id' => $entry->reversalOf->id, 'number' => $entry->reversalOf->number] : null,
                'reversedBy' => $entry->reversedBy ? ['id' => $entry->reversedBy->id, 'number' => $entry->reversedBy->number] : null,
                'sibling' => $sibling && $user->can(Permission::FinanceView->value, $sibling->entity_id)
                    ? ['id' => $sibling->id, 'number' => $sibling->number, 'entity' => $sibling->entity->code]
                    : null,
                'lines' => $entry->lines->map(fn (JournalLine $l) => [
                    'id' => $l->id,
                    'account' => ['id' => $l->account->id, 'code' => $l->account->code, 'name' => $l->account->name],
                    'debit' => Money::str(BigDecimal::of($l->debit)),
                    'credit' => Money::str(BigDecimal::of($l->credit)),
                    'amount' => Money::str(BigDecimal::of($l->amount)),
                    'currency' => $l->currency_code,
                    'rate' => Money::str(BigDecimal::of($l->rate)),
                    'counterparty' => $l->counterparty?->name,
                    'description' => $l->description,
                ])->values(),
                'totalDebit' => Money::str($entry->lines->reduce(fn (BigDecimal $s, JournalLine $l) => $s->plus($l->debit), BigDecimal::zero())),
                'totalCredit' => Money::str($entry->lines->reduce(fn (BigDecimal $s, JournalLine $l) => $s->plus($l->credit), BigDecimal::zero())),
                'descriptionHistory' => $entry->descriptionChanges->map(fn (JournalEntryDescriptionChange $c) => [
                    'id' => $c->id,
                    'old' => $c->old_description,
                    'new' => $c->new_description,
                    'by' => $c->changer?->name,
                    'at' => $c->created_at->toIso8601String(),
                ])->values(),
                'attachments' => $entry->attachments->map(fn (Attachment $a) => [
                    'id' => $a->id,
                    'name' => $a->original_name,
                    'size' => $a->size,
                    'uploadedBy' => $a->uploader?->name,
                ])->values(),
            ],
            'can' => [
                'makeRule' => $user->can(Permission::FinanceJournalManual->value, $entry->entity_id) && RuleStarters::canStartFrom($entry),
                'edit' => ! $entry->isPosted() && $canPost && ! in_array($entry->type, [JournalType::Reversal, JournalType::Value], true) && ! in_array($entry->meta['source'] ?? null, ['wallet', 'bank_import', 'invoice'], true),
                'post' => ! $entry->isPosted() && $canPost && (! $needsApproval || $approvals->canApprove($held, $user)),
                'delete' => ! $entry->isPosted() && $canPost && ! in_array($entry->meta['source'] ?? null, ['bank_import', 'invoice'], true),
                'reverse' => $entry->isPosted() && $canPost && $entry->type !== JournalType::Reversal && ! $entry->reversedBy && ! in_array($entry->meta['source'] ?? null, ['payroll', 'invoice'], true),
                'attach' => $user->can(Permission::FinancePost->value, $entry->entity_id),
                // Only this entry: a sibling's text is corrected on its own page.
                'describe' => $entry->isPosted() && $user->can(Permission::FinancePost->value, $entry->entity_id)
                    && ($entry->type !== JournalType::Manual || $user->can(Permission::FinanceJournalManual->value, $entry->entity_id))
                    && ! in_array($entry->meta['source'] ?? null, ['payroll', 'invoice'], true),
            ],
        ]);
    }

    /**
     * The posting rule it was recorded by, with the values given then.
     *
     * @return array{id: int, name: string, version: int, values: list<array{label: string, value: string}>}|null
     */
    private function rule(JournalEntry $entry): ?array
    {
        $version = isset($entry->meta['rule_version_id']) ? PostingRuleVersion::query()->with('rule')->find((int) $entry->meta['rule_version_id']) : null;
        if ($version === null) {
            return null;
        }
        $given = (array) ($entry->meta['values'] ?? []);
        $values = [];
        foreach ($version->definition['fields'] as $f) {
            $raw = (string) ($given[$f['key']] ?? '');
            if ($raw === '') {
                continue;
            }
            $values[] = ['label' => (string) $f['label'], 'value' => match ($f['kind']) {
                'account' => MoneyAccount::query()->whereKey((int) $raw)->value('name') ?? $raw,
                'counterparty' => Counterparty::query()->whereKey((int) $raw)->value('name') ?? $raw,
                default => $raw,
            }];
        }

        return ['id' => $version->rule->id, 'name' => $version->rule->name, 'version' => $version->version, 'values' => $values];
    }

    /**
     * The on-chain transfers this entry books, and the wallets it moves that
     * no transfer is linked to yet (booked by hand, still to be matched).
     *
     * @return array{transfers: list<array<string, mixed>>, unmatched: list<string>}
     */
    private function onchain(JournalEntry $entry): array
    {
        $transfers = WalletTransaction::query()->where('journal_entry_id', $entry->id)
            ->with(['wallet', 'walletToken.moneyAccount:id,gl_account_id'])->orderBy('occurred_at')->get();

        $linked = $transfers->map(fn (WalletTransaction $tx) => $tx->walletToken->moneyAccount->gl_account_id)->all();
        $unmatched = WalletToken::query()->with(['moneyAccount:id,name,gl_account_id'])
            ->whereHas('moneyAccount', fn ($q) => $q->whereIn('gl_account_id', $entry->lines->pluck('gl_account_id')))
            ->get()
            ->reject(fn (WalletToken $t) => in_array($t->moneyAccount->gl_account_id, $linked, true))
            ->map(fn (WalletToken $t) => $t->moneyAccount->name)
            ->unique()->values()->all();

        return [
            'transfers' => array_values($transfers->map(fn (WalletTransaction $tx) => [
                'id' => $tx->id,
                'wallet' => $tx->wallet->label,
                'direction' => $tx->direction,
                'amount' => Money::str(BigDecimal::of($tx->amount)),
                'currency' => $tx->currency_code,
                'fee' => $tx->fee_amount !== null ? Money::str(BigDecimal::of((string) $tx->fee_amount)) : null,
                'feeCurrency' => $tx->fee_currency,
                'occurredAt' => $tx->occurred_at->toIso8601String(),
                'hash' => $tx->tx_hash,
                'explorerUrl' => $tx->wallet->explorerTxUrl($tx->tx_hash),
            ])->all()),
            'unmatched' => array_values($unmatched),
        ];
    }

    public function post(Request $request, JournalEntry $entry, EntryChanges $changes): RedirectResponse
    {
        $this->ledgerCall(fn () => $changes->post($entry, $request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry posted.')]);

        return back();
    }

    public function reverse(Request $request, JournalEntry $entry, EntryChanges $changes): RedirectResponse
    {
        $changes->authorize($request->user(), $changes->group($entry));

        $data = $request->validate([
            'date' => ['nullable', 'date'],
            // Required here: the Reversals page is where people look for why.
            'reason' => ['required', 'string', 'max:255'],
        ]);
        $date = isset($data['date']) ? CarbonImmutable::parse($data['date'])->startOfDay() : null;

        $reversal = $this->ledgerCall(fn () => $changes->reverse($entry, $date, $request->user(), $data['reason'] ?? null));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entry reversed.')]);

        return to_route('finance.transactions.show', $reversal);
    }

    /** Correct a posted entry's description (the former one is kept). */
    public function describe(Request $request, JournalEntry $entry, EntryChanges $changes): RedirectResponse
    {
        $changes->authorize($request->user(), collect([$entry]));

        $data = $request->validate(['description' => ['required', 'string', 'max:500']]);

        $this->ledgerCall(fn () => $changes->describe($entry, $data['description'], $request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Description updated.')]);

        return back();
    }

    public function destroy(Request $request, JournalEntry $entry, EntryChanges $changes): RedirectResponse
    {
        $this->ledgerCall(fn () => $changes->delete($entry, $request->user()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft deleted.')]);

        return to_route('finance.transactions.index');
    }

    public function storeAttachment(Request $request, JournalEntry $entry): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $entry->entity_id);

        $request->validate(['files' => ['required', 'array', 'max:10'], 'files.*' => EntryAttachments::RULES]);
        EntryAttachments::add($entry, array_values($request->file('files')), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Files attached.')]);

        return back();
    }

    public function attachment(JournalEntry $entry, Attachment $attachment): StreamedResponse
    {
        Gate::authorize(Permission::FinanceView->value, $entry->entity_id);
        abort_unless($attachment->attachable_type === $entry->getMorphClass() && $attachment->attachable_id === $entry->id, 404);

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroyAttachment(Request $request, JournalEntry $entry, Attachment $attachment): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $entry->entity_id);
        abort_unless($attachment->attachable_type === $entry->getMorphClass() && $attachment->attachable_id === $entry->id, 404);

        // Evidence behind posted books stays.
        if ($entry->isPosted()) {
            throw (new LedgerException(__('Attachments of posted entries cannot be removed.'), 'attachments'))->toValidation();
        }

        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();
        Audit::log('attachment_removed', $entry, ['file' => $attachment->original_name]);

        return back();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function ledgerCall(callable $call): mixed
    {
        try {
            return $call();
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)?->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
