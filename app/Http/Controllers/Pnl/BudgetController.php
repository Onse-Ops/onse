<?php

namespace App\Http\Controllers\Pnl;

use App\Enums\BudgetStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\BudgetAmount;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\PnlLine;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Pnl\Budgets;
use App\Support\CurrentEntity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Budget versions (holding-wide) and their per-entity grid. budget.view /
 * budget.edit per entity (edits only while draft); approving and locking a
 * version needs global budget.approve.
 */
class BudgetController extends Controller
{
    public function __construct(private readonly Budgets $budgets) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::BudgetView), 403);

        return Inertia::render('budgets/index', [
            'versions' => BudgetVersion::query()->orderByDesc('year')->orderByDesc('id')->get()->map(fn (BudgetVersion $v) => [
                'id' => $v->id, 'year' => $v->year, 'name' => $v->name, 'status' => $v->status->value, 'statusLabel' => $v->status->label(),
            ]),
            'canCreate' => $user->can(Permission::BudgetEdit->value),
            'nextYear' => (int) now()->format('Y') + 1,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Versions are holding-wide: creating one needs budget.edit everywhere.
        abort_unless($user->can(Permission::BudgetEdit->value), 403);
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'name' => ['required', 'string', 'max:120'],
            'copy_from' => ['nullable', 'integer', 'exists:budget_versions,id'],
        ]);

        $version = $this->call(fn () => $this->budgets->create((int) $data['year'], $data['name'], $user, isset($data['copy_from']) ? BudgetVersion::query()->whereKey($data['copy_from'])->first() : null));

        return to_route('budgets.show', $version);
    }

    public function show(Request $request, BudgetVersion $version): Response
    {
        /** @var User $user */
        $user = $request->user();
        $entities = Entity::query()->accessibleBy($user, Permission::BudgetView)->orderBy('code')->get(['id', 'code', 'name', 'functional_currency', 'fiscal_year_start_month']);
        abort_if($entities->isEmpty(), 403);
        $entity = $entities->firstWhere('id', $request->integer('entity') ?: CurrentEntity::id($request)) ?? $entities->first();

        $months = $this->budgets->months($entity, $version->year);
        $amounts = BudgetAmount::query()->where('budget_version_id', $version->id)->where('entity_id', $entity->id)->get()
            ->groupBy('pnl_line_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn (BudgetAmount $a) => [$a->month->format('Y-m') => Money::str(Money::of($a->amount))]));

        return Inertia::render('budgets/show', [
            'version' => ['id' => $version->id, 'year' => $version->year, 'name' => $version->name, 'status' => $version->status->value, 'statusLabel' => $version->status->label()],
            'entities' => $entities->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name]),
            'entity' => ['id' => $entity->id, 'code' => $entity->code, 'currency' => $entity->functional_currency],
            'months' => array_map(fn ($m) => $m->format('Y-m'), $months),
            'lines' => PnlLine::query()->ordered()->get()->map(fn (PnlLine $l) => ['id' => $l->id, 'name' => $l->label(), 'kind' => $l->kind, 'type' => $l->type]),
            'amounts' => $amounts,
            'otherVersions' => BudgetVersion::query()->whereKeyNot($version->id)->orderByDesc('year')->get(['id', 'year', 'name']),
            'can' => [
                'edit' => $version->status === BudgetStatus::Draft && $user->can(Permission::BudgetEdit->value, $entity),
                'approve' => $user->can(Permission::BudgetApprove->value),
            ],
        ]);
    }

    public function save(Request $request, BudgetVersion $version): RedirectResponse
    {
        $entity = $this->editable($request);
        $data = $request->validate(['cells' => ['required', 'array']]);
        $this->call(fn () => $this->budgets->save($version, $entity, $data['cells']));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Budget saved.')]);

        return back();
    }

    /** Helpers: spread, adjust, from_actuals, from_compensation. */
    public function apply(Request $request, BudgetVersion $version): RedirectResponse
    {
        $entity = $this->editable($request);
        $data = $request->validate([
            'action' => ['required', Rule::in(['spread', 'adjust', 'from_actuals', ...(Modules::on(Module::Employment) ? ['from_compensation'] : [])])],
            'pnl_line_id' => ['nullable', 'integer', Rule::exists('pnl_lines', 'id')->where('kind', 'line')],
            'annual' => ['nullable', 'string', 'max:40'],
            'percent' => ['nullable', 'string', 'max:20'],
        ]);

        $message = __('Budget updated.');
        $this->call(function () use ($data, $version, $entity, &$message) {
            $action = (string) $data['action'];
            if ($action === 'spread') {
                $this->budgets->spread($version, $entity, (int) ($data['pnl_line_id'] ?? throw new LedgerException(__('Choose a line.'), 'pnl_line_id')), $data['annual'] ?? '');
            } elseif ($action === 'adjust') {
                $this->budgets->adjust($version, $entity, $data['percent'] ?? '', isset($data['pnl_line_id']) ? (int) $data['pnl_line_id'] : null);
            } elseif ($action === 'from_actuals') {
                $this->budgets->fromActuals($version, $entity);
            } elseif (($missing = $this->budgets->fromCompensation($version, $entity)) !== []) {
                $message = __('Budget updated. No exchange rate for :currencies; that pay was skipped.', ['currencies' => implode(', ', $missing)]);
            }
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    public function transition(Request $request, BudgetVersion $version): RedirectResponse
    {
        Gate::authorize(Permission::BudgetApprove->value);
        $to = BudgetStatus::from($request->validate(['status' => ['required', Rule::enum(BudgetStatus::class)]])['status']);
        $this->call(fn () => $this->budgets->transition($version, $to, $request->user()));

        return back();
    }

    public function destroy(BudgetVersion $version): RedirectResponse
    {
        Gate::authorize(Permission::BudgetApprove->value);
        DB::transaction(function () use ($version) {
            // Locked so a concurrent approve can't slip in between check and delete.
            $locked = BudgetVersion::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== BudgetStatus::Draft) {
                throw (new LedgerException(__('Only a draft budget can be deleted.'), 'status'))->toValidation();
            }
            $locked->delete(); // amounts and alerts cascade
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Budget deleted.')]);

        return to_route('budgets.index');
    }

    private function editable(Request $request): Entity
    {
        $entity = Entity::query()->whereKey($request->integer('entity_id'))->firstOrFail();
        Gate::authorize(Permission::BudgetEdit->value, $entity);

        return $entity;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call();
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
    }
}
