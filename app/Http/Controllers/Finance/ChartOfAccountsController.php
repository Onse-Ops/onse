<?php

namespace App\Http\Controllers\Finance;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Categories;
use App\Models\Currency;
use App\Models\GlAccount;
use App\Models\User;
use App\Support\FinanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Per-entity chart of accounts. Changing it is an accountant's job, so it
 * needs finance.journal_manual (categories alone: CategoryController). System and money accounts keep their
 * structure; only names and descriptions of those can change.
 */
class ChartOfAccountsController extends Controller
{
    public function index(Request $request): Response
    {
        $entity = FinanceContext::entity($request, Permission::FinanceView);
        /** @var User $user */
        $user = $request->user();

        $accounts = GlAccount::query()->where('entity_id', $entity->id)->withCount('lines')->with('moneyAccount:id,gl_account_id,name')->orderBy('code')->get();

        return Inertia::render('finance/chart/index', [
            'entity' => ['id' => $entity->id, 'code' => $entity->code, 'name' => $entity->name, 'currency' => $entity->functional_currency],
            'entities' => FinanceContext::entities($user, Permission::FinanceView)->map->only(['id', 'code', 'name'])->values(),
            'accounts' => $accounts->map(fn (GlAccount $a) => [
                'id' => $a->id,
                'parentId' => $a->parent_id,
                'code' => $a->code,
                'name' => $a->name,
                'type' => $a->type->value,
                'typeLabel' => $a->type->label(),
                'currency' => $a->currency_code,
                'systemKey' => $a->system_key,
                'isIntercompany' => $a->is_intercompany || $a->counterpart_entity_id !== null,
                'isPostable' => $a->is_postable,
                'isActive' => $a->is_active,
                'isMoneyAccount' => $a->moneyAccount !== null,
                'description' => $a->description,
                'hasPostings' => $a->lines_count > 0,
            ])->values(),
            'types' => AccountType::options(),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->pluck('code'),
            'canManage' => $user->can(Permission::FinanceJournalManual->value, $entity),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'code' => ['required', 'string', 'max:32', 'regex:/^[0-9A-Za-z.\-]+$/', Rule::unique('gl_accounts')->where('entity_id', $request->integer('entity_id'))],
            ...$this->rules(),
            'type' => ['required', Rule::enum(AccountType::class)],
            'parent_id' => ['nullable', 'integer', Rule::exists('gl_accounts', 'id')->where('entity_id', $request->integer('entity_id'))->where('is_postable', false)],
            'is_postable' => ['required', 'boolean'],
            // Kept in one currency, e.g. client funds in EUR and in USD.
            'currency_code' => ['nullable', 'string', Rule::exists('currencies', 'code')],
            'is_intercompany' => ['sometimes', 'boolean'],
        ]);
        Gate::authorize(Permission::FinanceJournalManual->value, (int) $data['entity_id']);

        if (! $data['is_postable']) {
            $data['currency_code'] = null;
        }
        GlAccount::query()->create($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account added.')]);

        return back();
    }

    public function update(Request $request, GlAccount $account): RedirectResponse
    {
        Gate::authorize(Permission::FinanceJournalManual->value, $account->entity_id);

        $structural = $account->system_key === null && $account->moneyAccount()->doesntExist();

        $data = $request->validate([
            ...$this->rules(),
            'is_active' => ['required', 'boolean'],
            'is_intercompany' => ['sometimes', 'boolean'],
        ]);

        // Accounts the engine relies on must stay usable.
        if (! $structural) {
            unset($data['is_active'], $data['is_intercompany']);
        }

        if (isset($data['is_active']) && ! $data['is_active']) {
            Categories::assertUnused($account);
        }

        $account->update($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account saved.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
