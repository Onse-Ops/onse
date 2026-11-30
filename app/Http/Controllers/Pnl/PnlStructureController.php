<?php

namespace App\Http\Controllers\Pnl;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\BudgetAmount;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\PnlLine;
use App\Models\User;
use App\Support\CurrentEntity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The P&L structure (holding-wide, settings.manage) and the mapping of each
 * entity's revenue/expense accounts to it (finance.journal_manual).
 */
class PnlStructureController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $entities = Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get(['id', 'code', 'name']);
        $entity = $entities->firstWhere('id', $request->integer('entity') ?: CurrentEntity::id($request)) ?? $entities->first();

        $accounts = $entity ? GlAccount::query()->with('parent:id,pnl_line_id')->where('entity_id', $entity->id)
            ->whereIn('type', ['revenue', 'expense'])->where('is_postable', true)->orderBy('code')->get() : collect();

        return Inertia::render('pnl/structure', [
            'lines' => PnlLine::query()->ordered()->withCount('accounts')->get()->map(fn (PnlLine $l) => [
                'id' => $l->id, 'code' => $l->code, 'name' => $l->name, 'label' => $l->label(), 'kind' => $l->kind, 'type' => $l->type, 'accounts' => $l->accounts_count,
            ]),
            'entities' => $entities,
            'entityId' => $entity?->id,
            'accounts' => $accounts->map(fn (GlAccount $a) => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'type' => $a->type->value,
                'lineId' => $a->pnl_line_id,
                'inheritedLineId' => $a->pnl_line_id === null ? $a->parent?->pnl_line_id : null,
                'intercompany' => $a->is_intercompany,
            ])->values(),
            'canEditStructure' => $user->can(Permission::SettingsManage->value),
            'canMap' => $entity !== null && $user->can(Permission::FinanceJournalManual->value, $entity),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::SettingsManage->value);
        $data = $this->validated($request);

        PnlLine::query()->create([
            ...$data,
            'code' => Str::slug($data['name'], '_').'_'.Str::lower(Str::random(4)),
            'position' => (int) PnlLine::query()->max('position') + 10,
        ]);

        return back();
    }

    public function update(Request $request, PnlLine $line): RedirectResponse
    {
        Gate::authorize(Permission::SettingsManage->value);
        $data = $this->validated($request);
        if ($data['kind'] !== $line->kind && ($line->accounts()->exists() || BudgetAmount::query()->where('pnl_line_id', $line->id)->exists())) {
            throw ValidationException::withMessages(['kind' => __('Unmap its accounts and clear its budget first.')]);
        }
        $line->update($data);

        return back();
    }

    /** Move a line one place up or down. */
    public function move(Request $request, PnlLine $line): RedirectResponse
    {
        Gate::authorize(Permission::SettingsManage->value);
        $up = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'] === 'up';

        DB::transaction(function () use ($line, $up) {
            $lines = PnlLine::query()->ordered()->lockForUpdate()->get()->values();
            $i = $lines->search(fn (PnlLine $l) => $l->is($line));
            $j = $up ? $i - 1 : $i + 1;
            if ($i === false || ! isset($lines[$j])) {
                return;
            }
            $order = $lines->all();
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
            foreach ($order as $k => $l) {
                $l->update(['position' => ($k + 1) * 10]);
            }
        });

        return back();
    }

    public function destroy(PnlLine $line): RedirectResponse
    {
        Gate::authorize(Permission::SettingsManage->value);
        if ($line->accounts()->exists() || BudgetAmount::query()->where('pnl_line_id', $line->id)->exists()) {
            throw ValidationException::withMessages(['line' => __('Accounts or budgets use this line. Map them elsewhere first.')]);
        }
        $line->delete();

        return back();
    }

    public function map(Request $request, GlAccount $account): RedirectResponse
    {
        Gate::authorize(Permission::FinanceJournalManual->value, $account->entity_id);
        abort_unless(in_array($account->type->value, ['revenue', 'expense'], true), 422);
        $data = $request->validate(['pnl_line_id' => ['nullable', 'integer', Rule::exists('pnl_lines', 'id')->where('kind', 'line')]]);

        $new = $data['pnl_line_id'] ?? null;

        DB::transaction(function () use ($account, $new) {
            $account = GlAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $old = $account->pnl_line_id;
            $account->update(['pnl_line_id' => $new]);

            // Children follow their parent (config/pnl.php): sub-accounts that
            // still carry the parent's old line move with it; ones mapped on
            // purpose to another line keep theirs.
            $parents = [$account->id];
            while ($parents !== []) {
                $children = GlAccount::query()->whereIn('parent_id', $parents)
                    ->when($old === null, fn ($q) => $q->whereNull('pnl_line_id'), fn ($q) => $q->where('pnl_line_id', $old))
                    ->get();
                foreach ($children as $child) {
                    $child->update(['pnl_line_id' => $new]);
                }
                $parents = $children->modelKeys();
            }
        });

        return back();
    }

    /** @return array{name: string, kind: string, type: string} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(['line', 'subtotal'])],
            'type' => ['required', Rule::in(['revenue', 'expense'])],
        ]);
    }
}
