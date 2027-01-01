<?php

namespace App\Http\Controllers\Holding;

use App\Compliance\DirectorAccess;
use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\EntityOfficer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class OfficerController extends Controller
{
    public function store(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        $data = $this->validated($request);
        DB::transaction(function () use ($request, $entity, $data) {
            DirectorAccess::check($request->user(), $entity, $data);
            $entity->officers()->create($data);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Officer added.')]);

        return back();
    }

    public function update(Request $request, Entity $entity, EntityOfficer $officer): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);
        abort_unless($officer->entity_id === $entity->id, 404);

        $data = $this->validated($request, $officer);
        DB::transaction(function () use ($request, $entity, $data, $officer) {
            // As it is now, not as it was when the request began.
            $officer = EntityOfficer::query()->whereKey($officer->id)->lockForUpdate()->firstOrFail();
            DirectorAccess::check($request->user(), $entity, $data, $officer);
            $officer->update($data);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Officer saved.')]);

        return back();
    }

    public function destroy(Entity $entity, EntityOfficer $officer): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);
        abort_unless($officer->entity_id === $entity->id, 404);

        $officer->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Officer removed.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?EntityOfficer $officer = null): array
    {
        // New appointments need an active person; an existing appointment of a
        // since-archived person must stay editable (e.g. to set its end date).
        $keepsPerson = $officer !== null && (int) $request->input('person_id') === $officer->person_id;

        return $request->validate([
            'person_id' => ['required', 'integer', $keepsPerson ? Rule::exists('persons', 'id') : Rule::exists('persons', 'id')->whereNull('archived_at')],
            'role' => ['required', Rule::enum(OfficerRole::class)],
            'title' => ['nullable', 'string', 'max:255'],
            'can_sign' => ['required', 'boolean'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
