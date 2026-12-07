<?php

namespace App\Http\Controllers\People;

use App\Enums\TimeOffType;
use App\Http\Controllers\Controller;
use App\Models\CalendarEvent;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\User;
use App\People\TimeOff\PeopleCalendar;
use App\People\TimeOff\TimeOffAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * People calendar: time off, birthdays, holidays and company events, a month
 * at a time; requests waiting for this user; company events.
 */
class CalendarController extends Controller
{
    public function index(Request $request, PeopleCalendar $calendar): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PeopleCalendar::canOpen($user), 403);

        $month = is_string($request->query('month')) && preg_match('/^\d{4}-\d{2}$/', $request->query('month'))
            ? CarbonImmutable::createFromFormat('!Y-m', $request->query('month'))
            : CarbonImmutable::today()->startOfMonth();
        $visible = PeopleCalendar::entityIds($user);
        $entityId = $request->integer('entity') ?: null;
        if ($entityId !== null && ! in_array($entityId, $visible, true)) {
            $entityId = null;
        }
        // The grid shows whole weeks around the month.
        $from = $month->startOfMonth()->startOfWeek(CarbonImmutable::MONDAY);
        $to = $month->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY)->startOfDay();
        $person = $user->person;
        $hrIn = array_values(array_filter($visible, fn (int $id) => TimeOffAccess::isHr($user, $id)));

        return Inertia::render('people/calendar', [
            'month' => $month->format('Y-m'),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'entity' => $entityId,
            'entities' => Entity::query()->whereIn('id', $visible)->orderBy('code')->get(['id', 'code', 'name']),
            'items' => $calendar->items($user, $from, $to, $entityId),
            'toDecide' => $calendar->toDecide($user),
            'mine' => $person !== null ? PeopleCalendar::forPerson($user, $person) : null,
            'types' => TimeOffType::options(),
            // HR records leave for people in their companies.
            'recordFor' => $hrIn === [] ? [] : Engagement::query()->with('person:id,legal_name,preferred_name')->whereIn('entity_id', $hrIn)
                ->where('status', '!=', 'ended')->get()
                ->groupBy('person_id')
                ->map(fn ($rows) => ['id' => $rows->first()->person_id, 'name' => $rows->first()->person->displayName(), 'entityIds' => $rows->pluck('entity_id')->unique()->values()->all()])
                ->sortBy('name')->values()->all(),
            // Where this user may add events (null entity = the whole group).
            'eventEntities' => Entity::query()->whereIn('id', $visible)->orderBy('code')->get(['id', 'code', 'name'])
                ->filter(fn (Entity $e) => PeopleCalendar::canEditEvent($user, $e->id))->values(),
            'canAddGroupEvent' => PeopleCalendar::canEditEvent($user, null),
        ]);
    }

    public function storeEvent(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        abort_unless(PeopleCalendar::canEditEvent($request->user(), $data['entity_id']), 403);
        CalendarEvent::query()->create([...$data, 'created_by' => $request->user()?->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event added.')]);

        return back();
    }

    public function updateEvent(Request $request, CalendarEvent $event): RedirectResponse
    {
        abort_unless(PeopleCalendar::canEditEvent(request()->user(), $event->entity_id), 403);
        $data = $this->validated($request);
        abort_unless(PeopleCalendar::canEditEvent($request->user(), $data['entity_id']), 403);
        $event->update($data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event saved.')]);

        return back();
    }

    public function destroyEvent(CalendarEvent $event): RedirectResponse
    {
        abort_unless(PeopleCalendar::canEditEvent(request()->user(), $event->entity_id), 403);
        $event->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event deleted.')]);

        return back();
    }

    /** @return array{entity_id: int|null, title: string, description: string|null, kind: string, start_date: string, end_date: string|null, time: string|null, recurring: bool} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'entity_id' => ['nullable', 'integer', 'exists:entities,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'kind' => ['required', Rule::in(CalendarEvent::KINDS)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'time' => ['nullable', 'date_format:H:i'],
            'recurring' => ['boolean'],
        ]);

        return [
            'entity_id' => isset($data['entity_id']) ? (int) $data['entity_id'] : null,
            'title' => trim($data['title']),
            'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
            'kind' => $data['kind'],
            'start_date' => $data['start_date'],
            'end_date' => filled($data['end_date'] ?? null) && $data['end_date'] !== $data['start_date'] ? $data['end_date'] : null,
            'time' => $data['time'] ?? null,
            'recurring' => (bool) ($data['recurring'] ?? false),
        ];
    }
}
