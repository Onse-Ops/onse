<?php

namespace App\Http\Controllers\Finance;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Categories;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\PnlLine;
use App\Models\User;
use App\Support\FinanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Income and spending categories of a company (finance.categories to change). */
class CategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $entity = FinanceContext::entity($request, Permission::FinanceView);
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('finance/categories', [
            'entity' => ['id' => $entity->id, 'name' => $entity->name],
            'entities' => FinanceContext::entities($user, Permission::FinanceView)->map->only(['id', 'code', 'name'])->values(),
            'categories' => Categories::of($entity)->with('parent:id,name,pnl_line_id')->orderBy('code')->get()->map(fn (GlAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'kind' => $a->type === AccountType::Revenue ? 'income' : 'expense',
                'group' => $a->parent?->name,
                // Without a line of its own it counts where its parent does.
                'lineId' => $a->pnl_line_id ?? $a->parent?->pnl_line_id,
                'active' => $a->is_active,
                'canTurnOff' => Categories::canTurnOff($a),
            ])->values(),
            'groups' => Categories::groups($entity)->orderBy('code')->get()->map(fn (GlAccount $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'kind' => $a->type === AccountType::Revenue ? 'income' : 'expense',
            ])->values(),
            'lines' => PnlLine::query()->where('kind', 'line')->ordered()->get()->map(fn (PnlLine $l) => ['id' => $l->id, 'label' => $l->label()])->values(),
            'canManage' => $user->can(Permission::FinanceCategories->value, $entity),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['entity_id' => ['required', 'integer', 'exists:entities,id']]);
        $entity = Entity::query()->whereKey($request->integer('entity_id'))->firstOrFail();
        Gate::authorize(Permission::FinanceCategories->value, $entity);
        $data = $request->validate([...$this->rules(), 'group_id' => ['required', 'integer']]);
        $group = Categories::groups($entity)->whereKey($data['group_id'])->first()
            ?? throw ValidationException::withMessages(['group_id' => __('Choose a group from the list.')]);

        Categories::add($group, $data['name'], (int) $data['pnl_line_id']);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category added.')]);

        return back();
    }

    public function update(Request $request, GlAccount $category): RedirectResponse
    {
        Gate::authorize(Permission::FinanceCategories->value, $category->entity_id);
        abort_unless(Categories::of($category->entity)->whereKey($category->id)->exists(), 404);
        $data = $request->validate([...$this->rules(), 'active' => ['required', 'boolean']]);

        Categories::update($category, $data['name'], (int) $data['pnl_line_id'], (bool) $data['active']);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category saved.')]);

        return back();
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'pnl_line_id' => ['required', 'integer', Rule::exists('pnl_lines', 'id')->where('kind', 'line')],
        ];
    }
}
