<?php

namespace App\Http\Controllers\Finance;

use App\Crypto\CategoriseTransaction;
use App\Crypto\WalletMatches;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Approvals;
use App\Ledger\EntryChanges;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Support\CurrentEntity;
use App\Support\Like;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every draft in one place, with its lines, to post or delete in bulk —
 * e.g. the rows an assistant drafted from a card statement. A draft that
 * books a pending wallet transfer is offered with that transfer, linked
 * when it is posted. Payroll drafts are left to their run.
 */
class DraftController extends Controller
{
    public function index(Request $request, WalletMatches $matches, Approvals $approvals): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $visible = $user->access()->entityIdsWith(Permission::FinanceView);
        $entityId = $request->integer('entity') ?: CurrentEntity::id($request);
        if ($entityId && ! $user->can(Permission::FinanceView->value, $entityId)) {
            $entityId = null;
        }
        $filters = [
            'entity' => $entityId,
            'search' => trim((string) $request->query('search', '')),
            'creator' => $request->integer('creator') ?: null,
        ];

        $base = JournalEntry::query()
            ->where('status', JournalStatus::Draft)
            ->where(fn ($q) => $q->whereNull('meta->source')->orWhere('meta->source', '!=', 'payroll'))
            ->when($visible !== null, fn ($q) => $q->whereIn('entity_id', $visible));

        $entries = (clone $base)
            ->with(['entity:id,code,functional_currency', 'lines.account:id,code,name', 'lines.counterparty:id,name', 'creator:id,name'])
            ->when($filters['entity'], fn ($q, $id) => $q->where('entity_id', $id))
            ->when($filters['creator'], fn ($q, $id) => $q->where('created_by', $id))
            ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($w) => Like::orWhereContains($w, 'description', $filters['search'])))
            ->orderBy('date')->orderBy('id')
            ->paginate(100)
            ->withQueryString();

        $found = $matches->forDrafts(collect($entries->items()));

        $entries->through(function (JournalEntry $e) use ($user, $found, $approvals) {
            $canPost = $user->can(Permission::FinancePost->value, $e->entity_id)
                && ($e->type !== JournalType::Manual || $user->can(Permission::FinanceJournalManual->value, $e->entity_id));
            $source = $e->meta['source'] ?? null;
            $needsApproval = $approvals->needsApproval($e);
            $match = $found[$e->id] ?? null;
            $canLink = $match !== null && $canPost && $user->can(Permission::WalletsManage->value, $e->entity_id);

            return [
                'id' => $e->id,
                'date' => $e->date->toDateString(),
                'description' => $e->description,
                'typeLabel' => $e->type->label(),
                'entity' => $e->entity->code,
                'currency' => $e->entity->functional_currency,
                'isIntercompany' => $e->group_uuid !== null,
                'createdBy' => $e->creator?->name,
                'createdAt' => $e->created_at?->toIso8601String(),
                'total' => Money::str($e->lines->reduce(fn (BigDecimal $s, JournalLine $l) => $s->plus($l->debit), BigDecimal::zero())),
                'lines' => $e->lines->map(fn (JournalLine $l) => [
                    'id' => $l->id,
                    'account' => $l->account->code.' '.$l->account->name,
                    'debit' => Money::str(BigDecimal::of($l->debit)),
                    'credit' => Money::str(BigDecimal::of($l->credit)),
                    'amount' => $l->currency_code === $e->entity->functional_currency ? null : Money::str(BigDecimal::of($l->amount)),
                    'lineCurrency' => $l->currency_code,
                    'counterparty' => $l->counterparty?->name,
                ])->values(),
                'needsApproval' => $needsApproval,
                'match' => $canLink ? [
                    'id' => $match->id,
                    'wallet' => $match->wallet->label,
                    'direction' => $match->direction,
                    'amount' => Money::str(BigDecimal::of($match->amount)),
                    'currency' => $match->currency_code,
                    'occurredAt' => $match->occurred_at->toIso8601String(),
                    'hash' => $match->tx_hash,
                ] : null,
                'can' => [
                    'post' => $canPost && (! $needsApproval || $approvals->canApprove($e, $user)),
                    'edit' => $canPost && ! in_array($e->type, [JournalType::Reversal, JournalType::Value], true) && ! in_array($source, ['wallet', 'bank_import'], true),
                    'delete' => $canPost && ! in_array($source, ['wallet', 'bank_import'], true),
                ],
            ];
        });

        return Inertia::render('finance/drafts', [
            'entries' => $entries,
            'filters' => $filters,
            'entities' => Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get(['id', 'code']),
            'creators' => User::query()->whereIn('id', (clone $base)->select('created_by'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Post (linking any matched wallet transfer in the same step) or delete
     * the selected drafts. Each one succeeds or fails on its own.
     */
    public function bulk(Request $request, EntryChanges $changes, CategoriseTransaction $categorise): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'action' => ['required', 'in:post,delete'],
            'ids' => ['required', 'array', 'max:200'],
            'ids.*' => ['integer'],
            'links' => ['array'],
            'links.*' => ['nullable', 'integer'],
        ]);
        $links = $data['links'] ?? [];

        $done = 0;
        $failed = [];
        foreach ($data['ids'] as $id) {
            // Posting one side of an intercompany pair posts the other too.
            $entry = JournalEntry::query()->whereKey($id)->where('status', JournalStatus::Draft)->first();
            if ($entry === null) {
                continue;
            }
            try {
                DB::transaction(function () use ($entry, $data, $links, $user, $changes, $categorise) {
                    if ($data['action'] === 'delete') {
                        if (($entry->meta['source'] ?? null) === 'wallet') {
                            throw new LedgerException(__('This draft comes from the wallet inbox. Reopen the transfer there instead.'));
                        }
                        $changes->delete($entry, $user);

                        return;
                    }

                    $changes->post($entry, $user);
                    if ($txId = $links[$entry->id] ?? null) {
                        $tx = WalletTransaction::query()->with('wallet')->whereKey((int) $txId)->firstOrFail();
                        if ($user->cannot(Permission::WalletsManage->value, $tx->wallet->entity_id)) {
                            throw new AuthorizationException;
                        }
                        $categorise->handle($tx, 'link', ['journal_entry_id' => $entry->id], $user, post: true);
                    }
                });
                $done++;
            } catch (LedgerException|ValidationException $e) {
                $failed[] = $entry->description.': '.($e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage());
            } catch (AuthorizationException) {
                $failed[] = $entry->description.': '.__('This action is unauthorized.');
            }
        }

        Inertia::flash('toast', $failed === []
            ? ['type' => 'success', 'message' => __(':n items done.', ['n' => $done])]
            : ['type' => 'warning', 'message' => __(':n items done; :m failed: :reason', ['n' => $done, 'm' => count($failed), 'reason' => $failed[0]])]);

        return back();
    }
}
