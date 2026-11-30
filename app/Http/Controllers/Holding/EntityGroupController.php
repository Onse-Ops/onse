<?php

namespace App\Http\Controllers\Holding;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\EntityGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Holding-wide tags over entities. Managing them needs global entities.manage.
 */
class EntityGroupController extends Controller
{
    public function index(): Response
    {
        Gate::authorize(Permission::EntitiesManage->value);

        return Inertia::render('holding/groups', [
            'groups' => EntityGroup::query()->withCount('entities')->orderBy('name')->get()
                ->map(fn (EntityGroup $g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'color' => $g->color,
                    'description' => $g->description,
                    'entitiesCount' => $g->entities_count,
                ]),
            'colors' => EntityGroup::COLORS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        EntityGroup::create($this->validated($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group created.')]);

        return back();
    }

    public function update(Request $request, EntityGroup $group): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        $group->update($this->validated($request, $group));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group saved.')]);

        return back();
    }

    public function destroy(EntityGroup $group): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        $group->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group deleted.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?EntityGroup $group = null): array
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);

        return $request->validate([
            'name' => ['required', 'string', 'max:64', Rule::unique('entity_groups', 'name')->ignore($group?->id)],
            'color' => ['required', Rule::in(EntityGroup::COLORS)],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
    }
}
