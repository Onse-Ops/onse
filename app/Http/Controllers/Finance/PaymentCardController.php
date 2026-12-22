<?php

namespace App\Http\Controllers\Finance;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PaymentCard;
use App\Models\Person;
use App\Models\User;
use App\Support\CurrentEntity;
use App\Support\FinanceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Company cards behind commitments: last four digits and expiry only (finance.post per entity to change). */
class PaymentCardController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);
        $current = CurrentEntity::get($request);
        $today = CarbonImmutable::today();

        $cards = PaymentCard::query()->with(['entity:id,code', 'moneyAccount:id,name', 'person:id,legal_name,preferred_name'])
            ->withCount('commitments')
            ->with(['commitments' => fn ($q) => $q->where('is_active', true)->orderBy('description')])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinanceView)->select('id'))
            ->when($current !== null && $user->can(Permission::FinanceView->value, $current), fn ($q) => $q->where('entity_id', $current?->id))
            ->orderByRaw('archived_at is not null')->orderBy('expires_on')->orderBy('id')->get();

        $options = FinanceContext::formOptions($user, $cards->pluck('entity_id'));

        return Inertia::render('finance/cards', [
            'cards' => $cards->map(fn (PaymentCard $c) => [
                'id' => $c->id,
                'entityId' => $c->entity_id,
                'entity' => $c->entity->code,
                'label' => $c->label,
                'last4' => $c->last4,
                'expiresOn' => $c->expires_on->toDateString(),
                'expiresInDays' => (int) $today->diffInDays($c->expires_on, false),
                'accountId' => $c->money_account_id,
                'account' => $c->moneyAccount?->name,
                'personId' => $c->person_id,
                'person' => $c->person?->displayName(),
                'archived' => $c->archived_at !== null,
                // What to move to a new card before this one expires.
                'commitments' => $c->commitments->pluck('description')->all(),
                'used' => (int) $c->getAttribute('commitments_count') > 0,
                'canManage' => $user->can(Permission::FinancePost->value, $c->entity_id),
            ]),
            'entities' => $options['entities'],
            'moneyAccounts' => $options['moneyAccounts'],
            'persons' => $user->access()->canAnywhere(Permission::FinancePost)
                ? Person::query()->active()->orderBy('legal_name')->get(['id', 'legal_name', 'preferred_name'])->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->displayName()])->values()
                : [],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        PaymentCard::query()->create($this->validated($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Card added.')]);

        return back();
    }

    public function update(Request $request, PaymentCard $card): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $card->entity_id);
        // Commitments of its entity use it: it stays there.
        $request->merge(['entity_id' => $card->entity_id]);
        $card->update($this->validated($request, $card));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Card saved.')]);

        return back();
    }

    /** Archive (no longer offered; commitments keep it) or bring back. */
    public function archive(Request $request, PaymentCard $card): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $card->entity_id);
        $archive = $request->validate(['archived' => ['required', 'boolean']])['archived'];
        $card->forceFill(['archived_at' => $archive ? now() : null])->save();
        Inertia::flash('toast', ['type' => 'success', 'message' => $archive ? __('Card archived.') : __('Card restored.')]);

        return back();
    }

    public function destroy(PaymentCard $card): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $card->entity_id);
        DB::transaction(function () use ($card) {
            // Commitments lock the card they take, so none slips in here.
            PaymentCard::query()->whereKey($card->id)->lockForUpdate()->first();
            if ($card->commitments()->exists()) {
                throw ValidationException::withMessages(['card' => __('Commitments use this card. Archive it instead.')]);
            }
            $card->delete();
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Card deleted.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?PaymentCard $card = null): array
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'label' => ['required', 'string', 'max:80',
                // A full card number must not end up in the name either, however its digits are separated.
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (preg_match('/\d(?:[^\p{L}\d]*\d){11,}/u', (string) $value) === 1) {
                        $fail(__('Never enter the full card number.'));
                    }
                }],
            'last4' => ['required', 'digits:4'],
            'exp_month' => ['required', 'integer', 'between:1,12'],
            'exp_year' => ['required', 'integer', 'between:2000,2100'],
            'money_account_id' => ['nullable', 'integer'],
            'person_id' => ['nullable', 'integer', $card !== null && $request->integer('person_id') === $card->person_id
                ? Rule::exists('persons', 'id') : Rule::exists('persons', 'id')->whereNull('archived_at')],
        ]);
        Gate::authorize(Permission::FinancePost->value, (int) $data['entity_id']);

        if (filled($data['money_account_id'] ?? null)) {
            $account = MoneyAccount::query()->whereKey($data['money_account_id'])->where('entity_id', $data['entity_id'])->first();
            if ($account === null || ($account->archived_at !== null && $account->id !== $card?->money_account_id)) {
                throw ValidationException::withMessages(['money_account_id' => __('Choose an account of this company.')]);
            }
        }

        return [
            'entity_id' => (int) $data['entity_id'],
            'label' => trim($data['label']),
            'last4' => $data['last4'],
            'expires_on' => CarbonImmutable::create((int) $data['exp_year'], (int) $data['exp_month'], 1)?->endOfMonth()->toDateString(),
            'money_account_id' => $data['money_account_id'] ?? null,
            'person_id' => $data['person_id'] ?? null,
        ];
    }
}
