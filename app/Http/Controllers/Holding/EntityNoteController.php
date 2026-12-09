<?php

namespace App\Http\Controllers\Holding;

use App\Audit\Audit;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\EntityNote;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * A company's note log. Its managers add notes and edit their own; a
 * holding-wide entity manager may remove anyone's.
 */
class EntityNoteController extends Controller
{
    public function store(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        /** @var User $user */
        $user = $request->user();
        $note = $entity->noteLog()->create(['author_id' => $user->id, ...$this->validated($request)]);
        Audit::log('note_added', $entity, ['note_id' => $note->id], $user, 'holding');

        return back();
    }

    public function update(Request $request, EntityNote $note): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($note->author_id === $user->id && $user->can(Permission::EntitiesManage->value, $note->entity), 403);

        $note->update($this->validated($request));
        Audit::log('note_edited', $note->entity, ['note_id' => $note->id], $user, 'holding');

        return back();
    }

    public function destroy(Request $request, EntityNote $note): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(
            $user->can(Permission::EntitiesManage->value)
            || ($note->author_id === $user->id && $user->can(Permission::EntitiesManage->value, $note->entity)),
            403,
        );

        $note->delete();
        Audit::log('note_deleted', $note->entity, ['note_id' => $note->id], $user, 'holding');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Note deleted.')]);

        return back();
    }

    /** @return array{body: string} */
    private function validated(Request $request): array
    {
        /** @var array{body: string} */
        return $request->validate(['body' => ['required', 'string', 'max:5000']]);
    }
}
