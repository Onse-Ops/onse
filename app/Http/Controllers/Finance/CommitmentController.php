<?php

namespace App\Http\Controllers\Finance;

use App\Commitments\CommitmentList;
use App\Commitments\Commitments;
use App\Counterparties\CounterpartyDocumentAccess;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\Entity;
use App\Models\PaymentCard;
use App\Models\User;
use App\Support\CurrentEntity;
use App\Support\FinanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Commitments: what is paid or received on repeat (finance.post per entity to change). */
class CommitmentController extends Controller
{
    public function index(Request $request, CommitmentList $list): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);
        $current = CurrentEntity::get($request);

        return Inertia::render('finance/commitments/index', [
            ...$list->build($user, $current !== null && $user->can(Permission::FinanceView->value, $current) ? $current->id : null),
            'canCreate' => $user->access()->canAnywhere(Permission::FinancePost),
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinancePost), 403);
        // ?counterparty=ID from its page.
        $counterparty = $request->filled('counterparty') ? Counterparty::query()->active()->find($request->integer('counterparty')) : null;

        return Inertia::render('finance/commitments/form', [
            'commitment' => null,
            'counterpartyId' => $counterparty?->id,
            'currentUserId' => $user->id,
            ...$this->options($user),
        ]);
    }

    public function store(Request $request, Commitments $commitments): RedirectResponse
    {
        $data = $this->validated($request);
        $entity = Entity::query()->whereKey($data['entity_id'])->firstOrFail();
        Gate::authorize(Permission::FinancePost->value, $entity);
        $this->save($request, $commitments, $entity, $data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Commitment added.')]);

        return to_route('finance.commitments.index');
    }

    public function edit(Request $request, Commitment $commitment): Response
    {
        /** @var User $user */
        $user = $request->user();
        Gate::authorize(Permission::FinancePost->value, $commitment->entity_id);

        return Inertia::render('finance/commitments/form', [
            'commitment' => [
                'id' => $commitment->id,
                'entity_id' => $commitment->entity_id,
                'type' => $commitment->type,
                'description' => $commitment->description,
                'counterparty_id' => $commitment->counterparty_id,
                'money_account_id' => $commitment->money_account_id,
                'category_id' => $commitment->category_id,
                'currency_code' => $commitment->currency(),
                'amount' => Money::str(Money::of($commitment->amount)),
                'amount_min' => $commitment->amount_min !== null ? Money::str(Money::of($commitment->amount_min)) : null,
                'amount_max' => $commitment->amount_max !== null ? Money::str(Money::of($commitment->amount_max)) : null,
                'every_months' => $commitment->every_months,
                'next_date' => $commitment->next_date->toDateString(),
                'end_date' => $commitment->end_date?->toDateString(),
                'is_active' => $commitment->is_active,
                'payment_method' => $commitment->payment_method?->value,
                'payment_card_id' => $commitment->payment_card_id,
                'grace_days' => $commitment->grace_days,
                'counterparty_document_id' => $commitment->counterparty_document_id,
                'renews_on' => $commitment->renews_on?->toDateString(),
                'notice_days' => $commitment->notice_days,
                'auto_renew' => $commitment->auto_renew,
                'creates_drafts' => $commitment->creates_drafts,
                'notes' => $commitment->notes,
                'responsible_ids' => $commitment->responsibles()->pluck('users.id')->all(),
            ],
            'counterpartyId' => null,
            'currentUserId' => $user->id,
            ...$this->options($user, $commitment),
        ]);
    }

    public function update(Request $request, Commitment $commitment, Commitments $commitments): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $commitment->entity_id);
        // A commitment stays in its entity; accounts are checked against it.
        $request->merge(['entity_id' => $commitment->entity_id]);
        $this->save($request, $commitments, $commitment->entity, $this->validated($request), $commitment);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Commitment saved.')]);

        return to_route('finance.commitments.index');
    }

    public function destroy(Commitment $commitment): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $commitment->entity_id);
        $commitment->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Commitment deleted.')]);

        return to_route('finance.commitments.index');
    }

    /** @param  array<string, mixed>  $data */
    private function save(Request $request, Commitments $commitments, Entity $entity, array $data, ?Commitment $commitment = null): void
    {
        /** @var User $user */
        $user = $request->user();
        try {
            $commitments->save($user, $entity, $data, $commitment);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'type' => ['required', Rule::in(['expense', 'income'])],
            'description' => ['required', 'string', 'max:255'],
            'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'money_account_id' => ['required', 'integer'],
            'category_id' => ['required', 'integer'],
            'currency_code' => ['nullable', 'string', Rule::exists('currencies', 'code')],
            'amount' => ['required', 'string', 'max:40'],
            'amount_min' => ['nullable', 'string', 'max:40'],
            'amount_max' => ['nullable', 'string', 'max:40'],
            'every_months' => ['required', Rule::in([1, 3, 6, 12])],
            'next_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:next_date'],
            'is_active' => ['sometimes', 'boolean'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'payment_card_id' => ['nullable', 'integer'],
            'grace_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'counterparty_document_id' => ['nullable', 'integer'],
            'renews_on' => ['nullable', 'date_format:Y-m-d'],
            'notice_days' => ['nullable', 'integer', 'min:0', 'max:730'],
            'auto_renew' => ['sometimes', 'boolean'],
            'creates_drafts' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'responsible_ids' => ['required', 'array', 'min:1', 'max:20'],
            'responsible_ids.*' => ['integer', 'distinct'],
        ], [], [
            'responsible_ids' => __('who looks after it'), 'money_account_id' => __('account'), 'category_id' => __('category'),
            'payment_method' => __('how it is paid'), 'description' => __('name'),
        ]);
        $data['responsible_ids'] = array_values(array_map(intval(...), $data['responsible_ids']));

        return $data;
    }

    /** @return array<string, mixed> */
    private function options(User $user, ?Commitment $commitment = null): array
    {
        $options = FinanceContext::formOptions($user, $commitment !== null ? [$commitment->entity_id] : []);
        $entityIds = Entity::query()->accessibleBy($user, Permission::FinancePost)->pluck('id');
        $readable = CounterpartyDocumentAccess::entityIds($user);
        $kept = $commitment !== null ? $commitment->responsibles()->pluck('users.id')->all() : [];

        return [
            ...$options,
            'methods' => PaymentMethod::options(),
            'cards' => PaymentCard::query()->whereIn('entity_id', $entityIds)
                ->where(fn ($q) => $q->whereNull('archived_at')->orWhere('id', $commitment?->payment_card_id))
                ->orderBy('label')->get()
                ->map(fn (PaymentCard $c) => ['id' => $c->id, 'entityId' => $c->entity_id, 'name' => $c->name(), 'accountId' => $c->money_account_id, 'expiresOn' => $c->expires_on->toDateString()])->values(),
            'documents' => CounterpartyDocument::query()->whereIn('entity_id', $entityIds)
                ->when($readable !== null, fn ($q) => $q->whereIn('entity_id', $readable))
                ->orderByDesc('id')->get()
                ->map(fn (CounterpartyDocument $d) => ['id' => $d->id, 'entityId' => $d->entity_id, 'counterpartyId' => $d->counterparty_id, 'name' => $d->displayName()])->values(),
            'users' => User::query()->humans()->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $kept))
                ->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->values(),
        ];
    }
}
