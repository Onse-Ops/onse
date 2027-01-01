<?php

namespace App\Http\Controllers\Finance;

use App\Banking\BankRules;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Models\BankRule;
use App\Models\Entity;
use App\Models\User;
use App\Support\FinanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Rules of the bank inbox: finance.post in their company, like booking the lines. */
class BankRuleController extends Controller
{
    public function __construct(private readonly BankRules $rules) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinancePost), 403);

        $rules = BankRule::query()->with(['entity:id,code', 'category', 'counterparty:id,name'])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinancePost)->select('id'))
            ->get()->sortBy([fn (BankRule $a, BankRule $b) => [$a->entity->code, mb_strtolower($a->text), $a->id] <=> [$b->entity->code, mb_strtolower($b->text), $b->id]]);

        return Inertia::render('finance/bank-rules', [
            'rules' => $rules->map(fn (BankRule $r) => [
                'id' => $r->id,
                'entityId' => $r->entity_id,
                'entity' => $r->entity->code,
                'direction' => $r->direction,
                'text' => $r->text,
                'categoryId' => $r->category_id,
                'category' => $r->category?->label(),
                'counterpartyId' => $r->counterparty_id,
                'counterparty' => $r->counterparty?->name,
                'autoPost' => $r->auto_post,
            ])->values(),
            ...FinanceContext::formOptions($user, $rules->pluck('entity_id')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(Request $request, BankRule $rule): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $rule->entity_id);

        return $this->save($request, $rule);
    }

    public function destroy(BankRule $rule): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $rule->entity_id);
        $rule->delete();

        return back();
    }

    private function save(Request $request, ?BankRule $rule): RedirectResponse
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'text' => ['required', 'string', 'max:120'],
            'category_id' => ['required', 'integer'],
            'counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'auto_post' => ['required', 'boolean'],
        ]);
        Gate::authorize(Permission::FinancePost->value, (int) $data['entity_id']);

        try {
            $this->rules->save((int) $data['entity_id'], [
                'direction' => (string) $data['direction'], 'text' => (string) $data['text'], 'category_id' => (int) $data['category_id'],
                'counterparty_id' => isset($data['counterparty_id']) ? (int) $data['counterparty_id'] : null, 'auto_post' => (bool) $data['auto_post'],
            ], $request->user(), $rule);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule saved.')]);

        return back();
    }
}
