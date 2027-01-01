<?php

namespace App\Http\Controllers\Finance\Wallets;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\User;
use App\Models\WalletRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WalletRuleController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::WalletsManage), 403);
        $entities = Entity::query()->accessibleBy($user, Permission::WalletsManage)->orderBy('code')->get(['id', 'code', 'name']);

        return Inertia::render('finance/wallets/rules', [
            'rules' => WalletRule::query()->with(['category:id,code,name', 'counterparty:id,name'])->whereIn('entity_id', $entities->pluck('id'))
                ->orderBy('entity_id')->orderBy('priority')->get()
                ->map(fn (WalletRule $r) => [
                    'id' => $r->id,
                    'entityId' => $r->entity_id,
                    'name' => $r->name,
                    'direction' => $r->direction,
                    'counterpartyAddress' => $r->counterparty_address,
                    'currency' => $r->currency_code,
                    'action' => $r->action,
                    'categoryId' => $r->category_id,
                    'category' => $r->category?->label(),
                    'counterpartyId' => $r->counterparty_id,
                    'counterparty' => $r->counterparty?->name,
                    'description' => $r->description,
                    'autoPost' => $r->auto_post,
                    'priority' => $r->priority,
                    'isActive' => $r->is_active,
                ]),
            'entities' => $entities,
            'categories' => GlAccount::query()
                ->where(fn ($q) => $q->where(fn ($e) => $e->categories(AccountType::Expense))->orWhere(fn ($r) => $r->categories(AccountType::Revenue)))
                ->whereIn('entity_id', $entities->pluck('id'))->offered()->orderedForPicker()->get()
                ->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'label' => $a->label(), 'type' => $a->type->value])->values(),
            'counterparties' => Counterparty::query()->active()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        Gate::authorize(Permission::WalletsManage->value, (int) $data['entity_id']);

        WalletRule::query()->create($data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule saved.')]);

        return back();
    }

    public function update(Request $request, WalletRule $rule): RedirectResponse
    {
        Gate::authorize(Permission::WalletsManage->value, $rule->entity_id);
        $data = $this->validated($request);
        Gate::authorize(Permission::WalletsManage->value, (int) $data['entity_id']);

        $rule->update($data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule saved.')]);

        return back();
    }

    public function destroy(WalletRule $rule): RedirectResponse
    {
        Gate::authorize(Permission::WalletsManage->value, $rule->entity_id);
        $rule->delete();

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'name' => ['required', 'string', 'max:120'],
            'direction' => ['required', Rule::in(['in', 'out', 'any'])],
            'counterparty_address' => ['nullable', 'string', 'max:64'],
            'currency_code' => ['nullable', 'exists:currencies,code'],
            'action' => ['required', Rule::in(['expense', 'income', 'fee', 'ignore'])],
            'category_id' => ['nullable', 'required_if:action,expense,income', 'integer'],
            'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'description' => ['nullable', 'string', 'max:255'],
            'auto_post' => ['required', 'boolean'],
            'priority' => ['required', 'integer', 'min:1', 'max:1000'],
            'is_active' => ['required', 'boolean'],
        ]);

        if (in_array($data['action'], ['expense', 'income'], true)) {
            $type = $data['action'] === 'expense' ? AccountType::Expense : AccountType::Revenue;
            $ok = GlAccount::query()->categories($type)->where('entity_id', $data['entity_id'])->whereKey($data['category_id'])->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['category_id' => __('Choose a category of this entity that matches the action.')]);
            }
        } else {
            $data['category_id'] = null;
        }

        $address = trim((string) ($data['counterparty_address'] ?? ''));
        // EVM addresses are case-insensitive: store them lowercase.
        $data['counterparty_address'] = $address === '' ? null : (stripos($address, '0x') === 0 ? strtolower($address) : $address);

        return $data;
    }
}
