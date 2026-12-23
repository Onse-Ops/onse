<?php

namespace App\Http\Controllers\Finance;

use App\Commitments\PaymentMatcher;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\EntryAttachments;
use App\Ledger\LedgerException;
use App\Ledger\Rules\PostingRules;
use App\Ledger\Rules\RecordByRule;
use App\Ledger\Rules\RuleSubmissions;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PostingRule;
use App\Models\PostingRuleVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recording by a posting rule: finance (finance.post) posts or drafts; people
 * the rule is shared with send it in for review and see none of the books.
 */
class RuleEntryController extends Controller
{
    public function create(Request $request, PostingRule $rule): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PostingRules::canUse($user, $rule), 403);

        return $this->form($user, $rule, null, null);
    }

    public function store(Request $request, PostingRule $rule, RuleSubmissions $submissions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PostingRules::canUse($user, $rule), 403);
        $data = $this->validated($request);
        $files = $request->validate([
            // Uploads are off on the public demo (DemoGuard), recording is not.
            'files' => config('onse.demo') ? ['prohibited'] : ['nullable', 'array', 'max:10'],
            'files.*' => EntryAttachments::RULES,
        ])['files'] ?? [];

        $entry = $this->ledgerCall(fn () => $submissions->submit(
            $rule, $this->version($rule, $data), CarbonImmutable::parse($data['date'])->startOfDay(), $data['description'] ?? null,
            (array) $request->input('values', []), $user, $request->boolean('post'), array_values($files),
        ));

        if (! $user->can(Permission::FinancePost->value, $rule->entity_id)) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Sent to finance for review.')]);

            return to_route('portal');
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $entry->isPosted() ? __('Entry posted.') : ($request->boolean('post') ? __('Saved as a draft: it is above the approval limit, approvers were notified.') : __('Draft saved.'))]);

        return to_route('finance.transactions.show', $entry);
    }

    public function edit(Request $request, JournalEntry $entry): Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->form($user, $this->ruleOfDraft($entry), $entry, $request->query('back') === 'drafts' ? 'drafts' : null);
    }

    public function update(Request $request, JournalEntry $entry, RecordByRule $record): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $rule = $this->ruleOfDraft($entry);
        $data = $this->validated($request);

        $saved = $this->ledgerCall(fn () => $record->handle(
            $rule, $this->version($rule, $data), CarbonImmutable::parse($data['date'])->startOfDay(), $data['description'] ?? null,
            (array) $request->input('values', []), $user, $request->boolean('post'), $entry,
        ));
        if ($saved->isPosted()) {
            PaymentMatcher::entryPostedAfterCommit($saved);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $saved->isPosted() ? __('Entry posted.') : ($request->boolean('post') ? __('Saved as a draft: it is above the approval limit, approvers were notified.') : __('Draft saved.'))]);

        return $request->query('back') === 'drafts' ? to_route('finance.drafts.index') : to_route('finance.transactions.show', $saved);
    }

    /** The entry these values would make (only for those who see the books). */
    public function preview(Request $request, PostingRule $rule, RecordByRule $record): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        Gate::authorize(Permission::FinanceView->value, $rule->entity_id);
        Gate::authorize(Permission::FinancePost->value, $rule->entity_id);
        $data = $this->validated($request);

        return response()->json($this->ledgerCall(fn () => PostingRuleController::entry($rule->entity, $record->build(
            $rule->entity, $this->version($rule, $data)->definition, CarbonImmutable::parse($data['date'])->startOfDay(),
            (array) $request->input('values', []), $data['description'] ?? null, $rule->name,
        ))));
    }

    private function form(User $user, PostingRule $rule, ?JournalEntry $entry, ?string $back): Response
    {
        $version = $rule->current();
        $kinds = array_column($version->definition['fields'], 'kind');
        $mayPost = $user->can(Permission::FinancePost->value, $rule->entity_id);

        return Inertia::render('finance/rules/record', [
            'rule' => [
                'id' => $rule->id, 'name' => $rule->name, 'description' => $rule->description, 'versionId' => $version->id,
                'fields' => $version->definition['fields'],
                'entity' => ['id' => $rule->entity_id, 'name' => $rule->entity->name, 'currency' => $rule->entity->functional_currency],
            ],
            'entry' => $entry !== null ? [
                'id' => $entry->id,
                'date' => $entry->date->toDateString(),
                'description' => ($entry->meta['own_description'] ?? false) ? $entry->description : '',
                'values' => (object) ($entry->meta['values'] ?? []),
                // The rule changed since: its form may ask for something else now.
                'ruleChanged' => (int) ($entry->meta['rule_version_id'] ?? 0) !== $version->id,
            ] : null,
            'back' => $back,
            'today' => now()->toDateString(),
            'mayPost' => $mayPost,
            'mayPreview' => $mayPost && $user->can(Permission::FinanceView->value, $rule->entity_id),
            'mayAttach' => $entry === null && ! config('onse.demo'),
            // Only the lists this form asks from.
            'moneyAccounts' => in_array('account', $kinds, true) ? MoneyAccount::query()->active()->where('entity_id', $rule->entity_id)->orderBy('name')->get()
                ->map(fn (MoneyAccount $m) => ['id' => $m->id, 'name' => $m->name, 'currency' => $m->currency_code])->values() : [],
            'counterparties' => in_array('counterparty', $kinds, true) ? Counterparty::query()->active()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Counterparty $c) => ['id' => $c->id, 'name' => $c->name])->values() : [],
            'currencies' => in_array('currency', $kinds, true) ? Currency::query()->where('is_active', true)->orderBy('code')->pluck('code') : [],
        ]);
    }

    private function ruleOfDraft(JournalEntry $entry): PostingRule
    {
        abort_unless($entry->type === JournalType::Rule, 404);
        Gate::authorize(Permission::FinancePost->value, $entry->entity_id);
        abort_if($entry->isPosted(), 409, __('Posted entries cannot be changed. Reverse the entry instead.'));

        return PostingRule::query()->findOrFail((int) ($entry->meta['rule_id'] ?? 0));
    }

    /**
     * The version the person filled in; refused when it is no longer current,
     * as the entry would differ from what they saw.
     *
     * @param  array<string, mixed>  $data
     */
    private function version(PostingRule $rule, array $data): PostingRuleVersion
    {
        $version = $rule->current();
        if ($version->id !== (int) $data['version_id']) {
            throw new LedgerException(__('This rule was changed meanwhile. Reload the page and check the entry again.'), 'entry');
        }

        return $version;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'version_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'description' => ['nullable', 'string', 'max:500'],
            'values' => ['nullable', 'array'],
            'post' => ['sometimes', 'boolean'],
        ]);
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
}
