<?php

namespace App\Http\Controllers\People;

use App\Enums\TimeOffType;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\Person;
use App\Models\TimeOffRequest;
use App\Models\User;
use App\People\TimeOff\TimeOff;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Asking for, deciding and cancelling time off (rules in App\People\TimeOff). */
class TimeOffController extends Controller
{
    public function store(Request $request, TimeOff $timeOff): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            // Empty: the signed-in person; else HR records it for someone.
            'person_id' => ['nullable', 'integer', 'exists:persons,id'],
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'type' => ['required', Rule::enum(TimeOffType::class)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'start_half' => ['boolean'],
            'end_half' => ['boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $person = isset($data['person_id']) ? Person::query()->whereKey((int) $data['person_id'])->firstOrFail() : $user->person;
        abort_if($person === null, 404);

        $record = $timeOff->request($user, $person, Entity::query()->whereKey((int) $data['entity_id'])->firstOrFail(), $data);
        Inertia::flash('toast', ['type' => 'success', 'message' => $record->decided_by !== null ? __('Time off recorded.') : __('Time off requested. You will get an email when it is decided.')]);

        return back();
    }

    public function decide(Request $request, TimeOffRequest $timeOff, TimeOff $service): RedirectResponse
    {
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:2000']]);
        /** @var User $user */
        $user = $request->user();
        $service->decide($timeOff, $user, (bool) $data['approve'], $data['note'] ?? null);
        Inertia::flash('toast', ['type' => 'success', 'message' => $data['approve'] ? __('Time off approved.') : __('Time off rejected.')]);

        return back();
    }

    public function cancel(Request $request, TimeOffRequest $timeOff, TimeOff $service): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $service->cancel($timeOff, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Time off cancelled.')]);

        return back();
    }
}
