<?php

namespace App\Http\Controllers\Holding;

use App\Audit\Audit;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\Holiday;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/** A company's people policy: leave allowance, notice period, work week, holidays. */
class PeoplePolicyController extends Controller
{
    public function update(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $entity);
        $data = $request->validate([
            'annual_leave_days' => ['nullable', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
            'leave_carry_over_days' => ['nullable', 'numeric', 'min:0', 'max:366', 'multiple_of:0.5'],
            'notice_period_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'work_week' => ['required', 'array', 'min:1'],
            'work_week.*' => ['integer', 'between:1,7', 'distinct'],
        ]);
        $week = array_values(array_map('intval', $data['work_week']));
        sort($week);

        $entity->forceFill([
            'annual_leave_days' => $data['annual_leave_days'] ?? null,
            'leave_carry_over_days' => $data['leave_carry_over_days'] ?? 0,
            'notice_period_days' => $data['notice_period_days'] ?? null,
            'work_week' => $week === [1, 2, 3, 4, 5] ? null : $week,
        ]);
        if ($entity->isDirty()) {
            $changes = array_keys($entity->getDirty());
            $entity->save();
            Audit::log('people_policy_updated', $entity, ['entity_id' => $entity->id, 'fields' => $changes], log: 'people');
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('People policy saved.')]);

        return back();
    }

    public function storeHoliday(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $entity);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:255'],
            'recurring' => ['boolean'],
        ]);
        $entity->hasMany(Holiday::class)->create(['date' => $data['date'], 'name' => trim($data['name']), 'recurring' => (bool) ($data['recurring'] ?? false)]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Holiday added.')]);

        return back();
    }

    public function destroyHoliday(Entity $entity, Holiday $holiday): RedirectResponse
    {
        Gate::authorize(Permission::PeopleManage->value, $entity);
        abort_unless($holiday->entity_id === $entity->id, 404);
        $holiday->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Holiday deleted.')]);

        return back();
    }
}
