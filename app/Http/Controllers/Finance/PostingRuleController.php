<?php

namespace App\Http\Controllers\Finance;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Ledger\Rules\PostingRules;
use App\Ledger\Rules\RecordByRule;
use App\Ledger\Rules\RuleDefinition;
use App\Ledger\Rules\RuleStarters;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PostingRule;
use App\Models\PostingRuleVersion;
use App\Models\User;
use App\Support\CurrentEntity;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Posting rules themselves (finance.journal_manual in their company to change). */
class PostingRuleController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);
        $current = CurrentEntity::get($request);

        $rules = PostingRule::query()->with(['entity:id,code,name,functional_currency', 'sharedWith:id,name'])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinanceView)->select('id'))
            ->when($current !== null && $user->can(Permission::FinanceView->value, $current), fn ($q) => $q->where('entity_id', $current->id))
            ->orderByDesc('is_active')->orderBy('name')->get();

        return Inertia::render('finance/rules/index', [
            'rules' => $rules->map(fn (PostingRule $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'description' => $r->description,
                'entity' => $r->entity->code,
                'currency' => $r->entity->functional_currency,
                'version' => $r->version,
                'isActive' => $r->is_active,
                'approvalLimit' => $r->approval_limit !== null ? Money::str(Money::of($r->approval_limit)) : null,
                'sharedWith' => $r->sharedWith->pluck('name')->sort()->values(),
                'entries' => PostingRules::entries($r)->count(),
                'can' => [
                    'use' => PostingRules::canUse($user, $r),
                    'edit' => $user->can(Permission::FinanceJournalManual->value, $r->entity_id),
                ],
            ])->values(),
            'canCreate' => $user->access()->canAnywhere(Permission::FinanceJournalManual),
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceJournalManual), 403);

        $entityId = CurrentEntity::id($request);
        $start = null;
        if ($request->filled('entry')) {
            $entry = JournalEntry::query()->with(['entity', 'lines.account'])->findOrFail($request->integer('entry'));
            Gate::authorize(Permission::FinanceView->value, $entry->entity_id);
            Gate::authorize(Permission::FinanceJournalManual->value, $entry->entity_id);
            abort_unless(RuleStarters::canStartFrom($entry), 404);
            $entityId = $entry->entity_id;
            $start = RuleStarters::fromEntry($entry);
        }

        return Inertia::render('finance/rules/form', [
            'rule' => null,
            'start' => $start,
            'defaultEntityId' => $entityId,
            'readyMade' => RuleStarters::readyMade(),
            ...$this->options($user, keep: $start !== null ? $entityId : null),
        ]);
    }

    public function store(Request $request, PostingRules $rules): RedirectResponse
    {
        $data = $this->validated($request);
        $entity = Entity::query()->findOrFail((int) $data['entity_id']);
        Gate::authorize(Permission::FinanceJournalManual->value, $entity);
        $this->ledgerCall(fn () => $rules->save($request->user(), $entity, $data));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule added.')]);

        return to_route('finance.rules.index');
    }

    public function edit(Request $request, PostingRule $rule): Response
    {
        /** @var User $user */
        $user = $request->user();
        Gate::authorize(Permission::FinanceJournalManual->value, $rule->entity_id);

        return Inertia::render('finance/rules/form', [
            'rule' => [
                'id' => $rule->id,
                'entity_id' => $rule->entity_id,
                'name' => $rule->name,
                'description' => $rule->description,
                'is_active' => $rule->is_active,
                'approval_limit' => $rule->approval_limit !== null ? Money::str(Money::of($rule->approval_limit)) : null,
                'version' => $rule->version,
                'definition' => $rule->current()->definition,
                'user_ids' => $rule->sharedWith()->pluck('users.id'),
                'hasEntries' => PostingRules::entries($rule)->exists(),
                'versions' => $rule->versions()->with('creator:id,name')->get()
                    ->map(fn (PostingRuleVersion $v) => ['version' => $v->version, 'by' => $v->creator?->name, 'at' => $v->created_at?->toIso8601String()])->values(),
            ],
            'start' => null,
            'defaultEntityId' => $rule->entity_id,
            'readyMade' => [],
            ...$this->options($user, $rule),
        ]);
    }

    public function update(Request $request, PostingRule $rule, PostingRules $rules): RedirectResponse
    {
        Gate::authorize(Permission::FinanceJournalManual->value, $rule->entity_id);
        // A rule stays in its company: its accounts are from there.
        $request->merge(['entity_id' => $rule->entity_id]);
        $data = $this->validated($request, $rule);
        $this->ledgerCall(fn () => $rules->save($request->user(), $rule->entity, $data, $rule, isset($data['version']) ? (int) $data['version'] : null));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule saved.')]);

        return to_route('finance.rules.index');
    }

    public function destroy(PostingRule $rule, PostingRules $rules): RedirectResponse
    {
        Gate::authorize(Permission::FinanceJournalManual->value, $rule->entity_id);
        $this->ledgerCall(fn () => $rules->delete($rule));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule deleted.')]);

        return to_route('finance.rules.index');
    }

    /** Try a rule that is still being written: the entry it would make. */
    public function preview(Request $request, RecordByRule $record): JsonResponse
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'name' => ['nullable', 'string', 'max:255'],
            'definition' => ['required', 'array'],
            'values' => ['nullable', 'array'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $entity = Entity::query()->findOrFail((int) $data['entity_id']);
        Gate::authorize(Permission::FinanceJournalManual->value, $entity);

        return response()->json($this->ledgerCall(fn () => self::entry($entity, $record->build(
            $entity, RuleDefinition::check($entity, (array) $request->input('definition')), CarbonImmutable::parse($data['date'])->startOfDay(),
            (array) $request->input('values', []), null, (string) ($data['name'] ?? ''),
        ))));
    }

    /**
     * A built entry for the preview table.
     *
     * @param  array{description: string, lines: list<LineInput>}  $built
     * @return array<string, mixed>
     */
    public static function entry(Entity $entity, array $built): array
    {
        $total = BigDecimal::zero();
        $lines = [];
        foreach ($built['lines'] as $l) {
            $functional = $l->functional ?? Money::convert($l->amount, $l->rate, $entity->functional_currency);
            $total = $l->debit ? $total->plus($functional) : $total;
            $lines[] = [
                'account' => $l->account->label(),
                'debit' => $l->debit ? Money::str($functional) : null,
                'credit' => $l->debit ? null : Money::str($functional),
                'amount' => Money::str($l->amount),
                'currency' => $l->currency,
                'rate' => Money::str($l->rate),
            ];
        }

        return ['description' => $built['description'], 'currency' => $entity->functional_currency, 'total' => Money::str($total), 'lines' => $lines];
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

    /** @return array<string, mixed> */
    private function validated(Request $request, ?PostingRule $rule = null): array
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'name' => ['required', 'string', 'max:255', Rule::unique('posting_rules')->where('entity_id', $request->integer('entity_id'))->ignore($rule?->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
            'approval_limit' => ['nullable', 'string', 'max:40'],
            'user_ids' => ['nullable', 'array', 'max:100'],
            'user_ids.*' => ['integer', 'distinct'],
            'version' => ['nullable', 'integer'],
            'definition' => ['required', 'array'],
        ]);
        // Its parts are checked by RuleDefinition; validated() would drop them.
        $data['definition'] = (array) $request->input('definition');

        return $data;
    }

    /** @return array<string, mixed> */
    private function options(User $user, ?PostingRule $rule = null, ?int $keep = null): array
    {
        $entities = Entity::query()->accessibleBy($user, Permission::FinanceJournalManual)->selectable(array_filter([$rule?->entity_id, $keep]))->orderBy('code')->get();
        $ids = $entities->pluck('id');
        $accounts = GlAccount::query()->whereIn('entity_id', $ids)->where('is_active', true)->whereNull('counterpart_entity_id')->orderBy('code')->get();
        $withCurrency = $accounts->filter(fn (GlAccount $a) => $a->is_postable && $a->currency_code !== null)->groupBy('parent_id');
        $kept = $rule !== null ? $rule->sharedWith()->pluck('users.id')->all() : [];

        return [
            'entities' => $entities->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'currency' => $e->functional_currency])->values(),
            'accounts' => $accounts->where('is_postable', true)
                ->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'code' => $a->code, 'label' => $a->label(), 'type' => $a->type->value, 'currency' => $a->currency_code])->values(),
            // Headers whose accounts are each kept in one currency ("Client funds / EUR, USD").
            'groups' => $accounts->filter(fn (GlAccount $a) => ! $a->is_postable && $withCurrency->has($a->id))
                ->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'label' => $a->label(), 'currencies' => $withCurrency[$a->id]->pluck('currency_code')->unique()->sort()->values()])->values(),
            'moneyAccounts' => MoneyAccount::query()->active()->whereIn('entity_id', $ids)->orderBy('name')->get()
                ->map(fn (MoneyAccount $m) => ['id' => $m->id, 'entityId' => $m->entity_id, 'name' => $m->name, 'currency' => $m->currency_code])->values(),
            'counterparties' => Counterparty::query()->active()->orderBy('name')->get(['id', 'name'])->map(fn (Counterparty $c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->pluck('code'),
            'users' => User::query()->humans()->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $kept))
                ->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values(),
        ];
    }
}
