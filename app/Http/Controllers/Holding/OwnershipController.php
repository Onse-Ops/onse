<?php

namespace App\Http\Controllers\Holding;

use App\Actions\Holding\SaveOwnership;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\EntityOwnership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class OwnershipController extends Controller
{
    public function store(Request $request, Entity $entity, SaveOwnership $save): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        $save->handle($entity, $this->validated($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shareholder added.')]);

        return back();
    }

    public function update(Request $request, Entity $entity, EntityOwnership $ownership, SaveOwnership $save): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);
        abort_unless($ownership->entity_id === $entity->id, 404);

        $save->handle($entity, $this->validated($request, $ownership), $ownership);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shareholding saved.')]);

        return back();
    }

    public function destroy(Entity $entity, EntityOwnership $ownership): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);
        abort_unless($ownership->entity_id === $entity->id, 404);

        $ownership->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shareholding deleted.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?EntityOwnership $ownership = null): array
    {
        $data = $request->validate([
            'owner_entity_id' => ['nullable', 'integer', 'exists:entities,id'],
            'owner_person_id' => ['nullable', 'integer', 'exists:persons,id'],
            'percentage' => ['required', 'numeric', 'gt:0', 'max:100', 'decimal:0,4'],
            'share_class' => ['nullable', 'string', 'max:64'],
            'shares' => ['nullable', 'integer', 'min:1'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        // A newly chosen entity owner must be one the editor can see; keeping
        // the existing (possibly hidden) owner while editing is fine.
        $ownerId = filled($data['owner_entity_id'] ?? null) ? (int) $data['owner_entity_id'] : null;
        $unchanged = $ownership !== null && $ownerId === $ownership->owner_entity_id;

        if ($ownerId !== null && ! $unchanged && ! $request->user()->can(Permission::EntitiesView->value, $ownerId)) {
            throw ValidationException::withMessages(['owner_entity_id' => __('The selected owner is invalid.')]);
        }

        return $data;
    }
}
