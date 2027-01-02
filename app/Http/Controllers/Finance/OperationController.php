<?php

namespace App\Http\Controllers\Finance;

use App\Commitments\PaymentMatcher;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\EntryAttachments;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordIntercompanyTransfer;
use App\Ledger\Operations\RecordManualJournal;
use App\Ledger\Operations\RecordTransfer;
use App\Ledger\RecordingHabits;
use App\Ledger\RecordOnce;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\CurrentEntity;
use App\Support\FinanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The simple "expense / income / transfer / intercompany / manual" forms.
 * Each turns its input into balanced journal lines via App\Ledger\Operations.
 */
class OperationController extends Controller
{
    /** Form types that can be created here. */
    private const TYPES = ['expense', 'income', 'transfer', 'intercompany', 'manual'];

    public function create(Request $request, string $type): Response
    {
        $journalType = $this->type($type);
        $this->authorizeType($request->user(), $journalType);

        $options = FinanceContext::formOptions($request->user());

        return Inertia::render('finance/transactions/form', [
            'type' => $journalType->value,
            'entry' => null,
            'defaults' => ['entityId' => CurrentEntity::id($request), 'date' => now()->toDateString()],
            'usual' => in_array($journalType, [JournalType::Expense, JournalType::Income], true)
                ? RecordingHabits::of($request->user(), $journalType, array_values($options['entities']->pluck('id')->all()))
                : null,
            'canAttach' => ! config('onse.demo'),
            ...$options,
        ]);
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        $journalType = $this->type($type);
        $this->authorizeType($request->user(), $journalType);

        $request->validate([
            'once' => ['nullable', 'string', 'max:64'],
            'files' => ['nullable', 'array', 'max:10', ...(config('onse.demo') ? ['prohibited'] : [])],
            'files.*' => EntryAttachments::RULES,
        ]);
        $files = array_values((array) $request->file('files'));

        ['entry' => $entry, 'before' => $before] = RecordOnce::handle(
            $request->user(),
            $request->filled('once') ? $request->string('once')->value() : null,
            [...$request->except(['once', 'files']), 'files' => array_map(fn (UploadedFile $f) => $f->getSize(), $files)],
            function () use ($request, $journalType, $files) {
                $entry = $this->record($request, $journalType, null);
                EntryAttachments::add($entry, $files, $request->user());

                return $entry;
            },
        );
        if ($before !== null) {
            Inertia::flash('toast', $before === 'same'
                ? ['type' => 'info', 'message' => __('This was saved already, so nothing was recorded twice.')]
                : ['type' => 'warning', 'message' => __('An earlier version of this form was saved already. What you changed since is not in it: please check.')]);

            return to_route('finance.transactions.show', $entry);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $entry->isPosted() ? __('Entry posted.') : ($request->boolean('post') ? __('Saved as a draft: it is above the approval limit, approvers were notified.') : __('Draft saved.'))]);

        return to_route('finance.transactions.show', $entry);
    }

    public function edit(Request $request, JournalEntry $entry): Response|RedirectResponse
    {
        // It has the form of its posting rule.
        if ($entry->type === JournalType::Rule) {
            return to_route('finance.rules.entries.edit', ['entry' => $entry->id, ...($request->query('back') === 'drafts' ? ['back' => 'drafts'] : [])]);
        }
        $this->authorizeDraft($request->user(), $entry);

        return Inertia::render('finance/transactions/form', [
            'type' => $entry->type->value,
            'entry' => [
                'id' => $entry->id,
                'entityId' => $entry->entity_id,
                'date' => $entry->date->toDateString(),
                'description' => $entry->description,
                'meta' => $entry->meta ?? [],
            ],
            'defaults' => ['entityId' => $entry->entity_id, 'date' => $entry->date->toDateString()],
            // Opened from the drafts list: saving and cancelling go back there.
            'back' => $request->query('back') === 'drafts' ? 'drafts' : null,
            ...FinanceContext::formOptions($request->user(), array_filter([$entry->entity_id, (int) ($entry->meta['from_entity_id'] ?? 0), (int) ($entry->meta['to_entity_id'] ?? 0)])),
        ]);
    }

    public function update(Request $request, JournalEntry $entry): RedirectResponse
    {
        $this->authorizeDraft($request->user(), $entry);

        $saved = $this->record($request, $entry->type, $entry);

        Inertia::flash('toast', ['type' => 'success', 'message' => $saved->isPosted() ? __('Entry posted.') : __('Draft saved.')]);

        return $request->query('back') === 'drafts'
            ? to_route('finance.drafts.index')
            : to_route('finance.transactions.show', $saved);
    }

    private function record(Request $request, JournalType $type, ?JournalEntry $draft): JournalEntry
    {
        /** @var User $user */
        $user = $request->user();
        $post = $request->boolean('post');

        $common = [
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:500'],
            'post' => ['sometimes', 'boolean'],
        ];

        try {
            if ($type === JournalType::Intercompany) {
                $data = $request->validate([
                    ...$common,
                    'from_entity_id' => ['required', 'integer'],
                    'to_entity_id' => ['required', 'integer', 'different:from_entity_id'],
                    'from_account_id' => ['required', 'integer'],
                    'to_account_id' => ['required', 'integer'],
                    'amount_from' => ['required'],
                    'amount_to' => ['nullable'],
                    'rate_from' => ['nullable'],
                    'rate_to' => ['nullable'],
                ]);
                Gate::authorize(Permission::FinancePost->value, (int) $data['from_entity_id']);
                Gate::authorize(Permission::FinancePost->value, (int) $data['to_entity_id']);

                [$a] = app(RecordIntercompanyTransfer::class)->handle($data, $user, $post, $draft?->group_uuid);

                return $a;
            }

            $data = $request->validate([...$common, 'entity_id' => ['required', 'integer'], ...$this->rules($type)]);
            Gate::authorize(Permission::FinancePost->value, (int) $data['entity_id']);
            if ($type === JournalType::Manual) {
                Gate::authorize(Permission::FinanceJournalManual->value, (int) $data['entity_id']);
            }
            // A draft stays in its entity.
            if ($draft !== null && (int) $data['entity_id'] !== $draft->entity_id) {
                throw new LedgerException(__('A draft cannot be moved to another entity. Delete it and record a new one.'), 'entity_id');
            }

            $entry = match ($type) {
                JournalType::Expense, JournalType::Income => app(RecordCashflow::class)->handle($type, $data, $user, $post, $draft),
                JournalType::Transfer => app(RecordTransfer::class)->handle($data, $user, $post, $draft),
                JournalType::Manual => app(RecordManualJournal::class)->handle($data, $user, $post, $draft),
                default => abort(404),
            };
            if ($draft !== null && $entry->isPosted()) {
                PaymentMatcher::entryPostedAfterCommit($entry);
            }

            return $entry;
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
    }

    /** @return array<string, mixed> */
    private function rules(JournalType $type): array
    {
        return match ($type) {
            JournalType::Expense, JournalType::Income => [
                'money_account_id' => ['required', 'integer'],
                'category_id' => ['required', 'integer'],
                'amount' => ['required'],
                'rate' => ['nullable'],
                'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            ],
            JournalType::Transfer => [
                'from_account_id' => ['required', 'integer'],
                'to_account_id' => ['required', 'integer'],
                'amount_from' => ['required'],
                'amount_to' => ['nullable'],
                'rate_from' => ['nullable'],
                'rate_to' => ['nullable'],
            ],
            JournalType::Manual => [
                'lines' => ['required', 'array', 'min:2', 'max:100'],
                'lines.*.account_id' => ['required', 'integer'],
                'lines.*.side' => ['required', 'in:debit,credit'],
                'lines.*.amount' => ['required'],
                'lines.*.currency' => ['nullable', 'string', 'exists:currencies,code'],
                'lines.*.rate' => ['nullable'],
                'lines.*.counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
                'lines.*.description' => ['nullable', 'string', 'max:500'],
            ],
            default => [],
        };
    }

    private function type(string $type): JournalType
    {
        abort_unless(in_array($type, self::TYPES, true), 404);

        return JournalType::from($type);
    }

    private function authorizeType(User $user, JournalType $type): void
    {
        abort_unless($user->access()->canAnywhere($type === JournalType::Manual ? Permission::FinanceJournalManual : Permission::FinancePost), 403);
    }

    private function authorizeDraft(User $user, JournalEntry $entry): void
    {
        abort_if($entry->isPosted(), 409, __('Posted entries cannot be changed. Reverse the entry instead.'));
        // Booked from the wallet inbox: change it there (reopen and categorise again).
        abort_if(($entry->meta['source'] ?? null) === 'wallet', 409, __('This entry comes from the wallet inbox. Reopen the transaction there instead.'));
        abort_if(($entry->meta['source'] ?? null) === 'bank_import', 409, __('This entry comes from the bank inbox. Reopen the line there instead.'));
        abort_unless(in_array($entry->type->value, self::TYPES, true), 404);

        foreach (JournalEntry::query()->where(fn ($q) => $q->whereKey($entry->id)->when($entry->group_uuid, fn ($q2, $g) => $q2->orWhere('group_uuid', $g)))->get() as $e) {
            Gate::forUser($user)->authorize(Permission::FinancePost->value, $e->entity_id);
        }
        if ($entry->type === JournalType::Manual) {
            Gate::forUser($user)->authorize(Permission::FinanceJournalManual->value, $entry->entity_id);
        }
    }
}
