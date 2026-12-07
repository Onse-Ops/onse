<?php

namespace App\People\TimeOff;

use App\Enums\EngagementStatus;
use App\Enums\TimeOffStatus;
use App\Enums\TimeOffType;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\TimeOffRequest;
use App\Models\User;
use App\Notifications\TimeOffChanged;
use App\People\PeopleAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of time-off requests: ask, decide, cancel. HR recording
 * leave for someone else (e.g. a sick day phoned in) books it approved.
 */
final class TimeOff
{
    /**
     * @param  array{type: string, start_date: string, end_date: string, start_half?: bool, end_half?: bool, note?: string|null}  $data
     */
    public function request(User $by, Person $person, Entity $entity, array $data): TimeOffRequest
    {
        $self = PeopleAccess::isSelf($by, $person);
        abort_unless($self || TimeOffAccess::isHr($by, $entity->id), 403);

        $from = CarbonImmutable::parse($data['start_date'])->startOfDay();
        $to = CarbonImmutable::parse($data['end_date'])->startOfDay();
        $type = TimeOffType::from($data['type']);

        return DB::transaction(function () use ($by, $person, $entity, $data, $from, $to, $type, $self) {
            // One writer per person at a time (no two overlapping requests).
            Person::query()->whereKey($person->id)->lockForUpdate()->first();

            $engaged = Engagement::query()->where('person_id', $person->id)->where('entity_id', $entity->id)
                ->where('status', '!=', EngagementStatus::Ended->value)->overlapping($from, $to)->exists();
            if (! $engaged) {
                throw ValidationException::withMessages(['entity_id' => __(':name does not work for :company on these dates.', ['name' => $person->displayName(), 'company' => $entity->name])]);
            }
            $clash = TimeOffRequest::query()->where('person_id', $person->id)->standing()->overlapping($from, $to)->exists();
            if ($clash) {
                throw ValidationException::withMessages(['start_date' => __('These dates overlap time off already requested or approved.')]);
            }
            $days = WorkCalendar::days($entity, $from, $to, (bool) ($data['start_half'] ?? false), (bool) ($data['end_half'] ?? false));
            if ($days->isZero()) {
                throw ValidationException::withMessages(['start_date' => __('There are no working days in these dates.')]);
            }

            $recordedByHr = ! $self;
            $request = TimeOffRequest::query()->create([
                'person_id' => $person->id,
                'entity_id' => $entity->id,
                'type' => $type,
                'start_date' => $from->toDateString(),
                'end_date' => $to->toDateString(),
                'start_half' => (bool) ($data['start_half'] ?? false),
                'end_half' => (bool) ($data['end_half'] ?? false),
                'days' => (string) $days,
                'note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
                'status' => $recordedByHr ? TimeOffStatus::Approved : TimeOffStatus::Requested,
                'requested_by' => $by->id,
                'decided_by' => $recordedByHr ? $by->id : null,
                'decided_at' => $recordedByHr ? now() : null,
            ]);

            TimeOffChanged::send($request, $recordedByHr ? 'approved' : 'requested', $by->name);

            return $request;
        });
    }

    public function decide(TimeOffRequest $request, User $by, bool $approve, ?string $note = null): void
    {
        abort_unless(TimeOffAccess::canDecide($by, $request), 403);

        DB::transaction(function () use ($request, $by, $approve, $note) {
            $locked = TimeOffRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== TimeOffStatus::Requested) {
                throw ValidationException::withMessages(['request' => __('This request was already decided or cancelled.')]);
            }
            if ($approve) {
                // Holidays may have been added since it was asked for.
                $locked->days = (string) WorkCalendar::days($locked->entity()->firstOrFail(), $locked->start_date, $locked->end_date, $locked->start_half, $locked->end_half);
            }
            $locked->forceFill([
                'status' => $approve ? TimeOffStatus::Approved : TimeOffStatus::Rejected,
                'decided_by' => $by->id,
                'decided_at' => now(),
                'decision_note' => filled($note) ? trim((string) $note) : null,
            ])->save();

            TimeOffChanged::send($locked, $approve ? 'approved' : 'rejected', $by->name);
        });
    }

    /**
     * The person withdraws a request, or time off that hasn't started; HR
     * (or the approver) may cancel any standing one.
     */
    public function cancel(TimeOffRequest $request, User $by): void
    {
        $request->loadMissing('person');
        $self = PeopleAccess::isSelf($by, $request->person);
        $decider = ! $self && (TimeOffAccess::isHr($by, $request->entity_id) || TimeOffAccess::isManager($by, $request->person_id, $request->entity_id));
        abort_unless($self || $decider, 403);

        DB::transaction(function () use ($request, $by, $self) {
            $locked = TimeOffRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            $started = $locked->start_date->lte(CarbonImmutable::today());
            if (! in_array($locked->status, [TimeOffStatus::Requested, TimeOffStatus::Approved], true)
                || ($self && $locked->status === TimeOffStatus::Approved && $started)) {
                throw ValidationException::withMessages(['request' => __('This time off can no longer be cancelled here. Ask HR.')]);
            }
            $locked->forceFill(['status' => TimeOffStatus::Cancelled])->save();

            if (! $self) {
                TimeOffChanged::send($locked, 'cancelled', $by->name);
            }
        });
    }
}
