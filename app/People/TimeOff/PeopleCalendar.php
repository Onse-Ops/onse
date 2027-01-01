<?php

namespace App\People\TimeOff;

use App\Enums\EngagementStatus;
use App\Enums\Permission;
use App\Enums\TimeOffStatus;
use App\Models\CalendarEvent;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Holiday;
use App\Models\Person;
use App\Models\TimeOffRequest;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\PeopleAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a user sees on the people calendar: the companies they work for or
 * read people in, with their colleagues' time off ("Away" unless they may see
 * more), shared birthdays (day and month only), holidays and company events.
 */
final class PeopleCalendar
{
    /**
     * Companies on this user's calendar: where they read people, or work.
     *
     * @return list<int>
     */
    public static function entityIds(User $user): array
    {
        $read = $user->access()->entityIdsWith(Permission::PeopleView);
        $ids = $read ?? Entity::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $person = $user->person;
        if ($person !== null) {
            $ids = [...$ids, ...Engagement::query()->where('person_id', $person->id)->where('status', '!=', EngagementStatus::Ended->value)->pluck('entity_id')->map(fn ($id) => (int) $id)->all()];
        }

        return array_values(array_unique($ids));
    }

    public static function canOpen(User $user): bool
    {
        return Modules::on(Module::Employment) && ($user->person !== null || $user->access()->canAnywhere(Permission::PeopleView));
    }

    /**
     * Everything in [from, to], optionally for one company.
     *
     * @return list<array<string, mixed>>
     */
    public function items(User $user, CarbonImmutable $from, CarbonImmutable $to, ?int $entityId = null): array
    {
        $entities = self::entityIds($user);
        if ($entityId !== null) {
            $entities = array_values(array_intersect($entities, [$entityId]));
        }
        if ($entities === []) {
            return [];
        }
        $codes = Entity::query()->whereIn('id', $entities)->pluck('code', 'id');

        return [
            ...$this->leave($user, $entities, $codes, $from, $to),
            ...$this->birthdays($entities, $from, $to),
            ...$this->holidays($entities, $codes, $from, $to),
            ...$this->events($user, $entities, $codes, $from, $to, $entityId === null),
        ];
    }

    /**
     * @param  list<int>  $entities
     * @param  Collection<int, string>  $codes
     * @return list<array<string, mixed>>
     */
    private function leave(User $user, array $entities, Collection $codes, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $myPersonId = $user->person?->id;

        return array_values(TimeOffRequest::query()->with('person:id,legal_name,preferred_name,user_id')->whereIn('entity_id', $entities)->standing()->overlapping($from, $to)
            ->orderBy('start_date')->get()
            // Pending requests: only the person and those who decide them.
            ->filter(fn (TimeOffRequest $r) => $r->status === TimeOffStatus::Approved || $r->person_id === $myPersonId || TimeOffAccess::canDecide($user, $r))
            ->map(fn (TimeOffRequest $r) => self::leaveRow($user, $r, $codes->get($r->entity_id)))
            ->all());
    }

    /** @return array<string, mixed> */
    public static function leaveRow(User $user, TimeOffRequest $r, ?string $entityCode = null): array
    {
        $details = TimeOffAccess::seesDetails($user, $r);
        $self = PeopleAccess::isSelf($user, $r->person);

        return [
            'kind' => 'leave',
            'id' => $r->id,
            'person' => ['id' => $r->person_id, 'name' => $r->person->displayName()],
            'entity' => $entityCode ?? $r->entity()->value('code'),
            'start' => $r->start_date->toDateString(),
            'end' => $r->end_date->toDateString(),
            'startHalf' => $r->start_half,
            'endHalf' => $r->end_half,
            'days' => rtrim(rtrim((string) $r->days, '0'), '.'),
            'status' => $r->status->value,
            'type' => $details ? $r->type->value : null,
            'typeLabel' => $details ? $r->type->label() : null,
            'note' => $details ? $r->note : null,
            'decisionNote' => $details ? $r->decision_note : null,
            'canDecide' => $r->status === TimeOffStatus::Requested && TimeOffAccess::canDecide($user, $r),
            'canCancel' => self::canCancel($user, $r, $self),
        ];
    }

    private static function canCancel(User $user, TimeOffRequest $r, bool $self): bool
    {
        if (! in_array($r->status, [TimeOffStatus::Requested, TimeOffStatus::Approved], true)) {
            return false;
        }
        if ($self) {
            return $r->status === TimeOffStatus::Requested || $r->start_date->gt(CarbonImmutable::today());
        }

        return TimeOffAccess::isHr($user, $r->entity_id) || TimeOffAccess::isManager($user, $r->person_id, $r->entity_id);
    }

    /**
     * Birthdays of colleagues who chose to share them (day and month).
     *
     * @param  list<int>  $entities
     * @return list<array<string, mixed>>
     */
    private function birthdays(array $entities, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $people = Person::query()->where('share_birthday', true)->whereNull('archived_at')
            ->whereHas('engagements', fn ($q) => $q->whereIn('entity_id', $entities)->where('status', '!=', EngagementStatus::Ended->value))
            ->get(['id', 'legal_name', 'preferred_name', 'date_of_birth']);

        $out = [];
        foreach ($people as $person) {
            if (! is_string($person->date_of_birth) || ! preg_match('/^\d{4}-(\d{2})-(\d{2})$/', $person->date_of_birth, $m)) {
                continue;
            }
            for ($year = $from->year; $year <= $to->year; $year++) {
                $day = min((int) $m[2], CarbonImmutable::create($year, (int) $m[1], 1)->daysInMonth);
                $date = CarbonImmutable::create($year, (int) $m[1], $day);
                if ($date->betweenIncluded($from, $to)) {
                    $out[] = ['kind' => 'birthday', 'person' => ['id' => $person->id, 'name' => $person->displayName()], 'start' => $date->toDateString(), 'end' => $date->toDateString()];
                }
            }
        }

        return $out;
    }

    /**
     * Holidays; the same day off in several companies is one item.
     *
     * @param  list<int>  $entities
     * @param  Collection<int, string>  $codes
     * @return list<array<string, mixed>>
     */
    private function holidays(array $entities, Collection $codes, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $byDay = [];
        foreach (Holiday::query()->whereIn('entity_id', $entities)->distinct()->pluck('entity_id') as $entityId) {
            foreach (WorkCalendar::holidays((int) $entityId, $from, $to) as $date => $name) {
                $key = $date.'|'.$name;
                $byDay[$key] ??= ['kind' => 'holiday', 'name' => $name, 'start' => $date, 'end' => $date, 'entities' => []];
                $byDay[$key]['entities'][] = $codes->get((int) $entityId);
            }
        }

        return array_values($byDay);
    }

    /**
     * @param  list<int>  $entities
     * @param  Collection<int, string>  $codes
     * @return list<array<string, mixed>>
     */
    private function events(User $user, array $entities, Collection $codes, CarbonImmutable $from, CarbonImmutable $to, bool $withGroupWide): array
    {
        $rows = CalendarEvent::query()
            ->where(fn ($q) => $q->whereIn('entity_id', $entities)->when($withGroupWide, fn ($w) => $w->orWhereNull('entity_id')))
            ->where(fn ($q) => $q->where('recurring', true)->orWhere(fn ($w) => $w->whereDate('start_date', '<=', $to->toDateString())
                ->where(fn ($e) => $e->whereDate('end_date', '>=', $from->toDateString())->orWhere(fn ($n) => $n->whereNull('end_date')->whereDate('start_date', '>=', $from->toDateString())))))
            ->orderBy('start_date')->get();

        $out = [];
        foreach ($rows as $event) {
            $length = (int) $event->start_date->diffInDays($event->lastDate());
            $years = $event->recurring ? range(max($from->year - 1, $event->start_date->year), $to->year) : [$event->start_date->year];
            foreach ($years as $year) {
                $start = $event->recurring ? $event->start_date->setYear($year) : $event->start_date;
                $end = $start->addDays($length);
                if ($start->gt($to) || $end->lt($from)) {
                    continue;
                }
                $out[] = [
                    'kind' => 'event',
                    'id' => $event->id,
                    'title' => $event->title,
                    'description' => $event->description,
                    'eventKind' => $event->kind,
                    'start' => $start->toDateString(),
                    'end' => $end->toDateString(),
                    'time' => $event->time,
                    'recurring' => $event->recurring,
                    'entityId' => $event->entity_id,
                    'entity' => $event->entity_id !== null ? $codes->get($event->entity_id) : null,
                    'canEdit' => self::canEditEvent($user, $event->entity_id),
                    // The stored dates, for editing.
                    'startDate' => $event->start_date->toDateString(),
                    'endDate' => $event->end_date?->toDateString(),
                ];
            }
        }

        return $out;
    }

    /** Group-wide events need people.manage everywhere; a company's, there. */
    public static function canEditEvent(User $user, ?int $entityId): bool
    {
        return $entityId === null ? $user->can(Permission::PeopleManage->value) : $user->can(Permission::PeopleManage->value, $entityId);
    }

    /**
     * Requests this user is asked to decide.
     *
     * @return list<array<string, mixed>>
     */
    public function toDecide(User $user): array
    {
        if (! Modules::on(Module::Employment)) {
            return [];
        }

        return array_values(TimeOffRequest::query()->with('person:id,legal_name,preferred_name,user_id')->where('status', TimeOffStatus::Requested->value)
            ->orderBy('start_date')->get()
            ->filter(fn (TimeOffRequest $r) => TimeOffAccess::canDecide($user, $r))
            ->map(fn (TimeOffRequest $r) => self::leaveRow($user, $r))
            ->all());
    }

    /**
     * A person's time off as this user may see it: balances and requests in
     * the companies they work for. Null when the user may not see it.
     *
     * @return array<string, mixed>|null
     */
    public static function forPerson(User $user, Person $person): ?array
    {
        if (! Modules::on(Module::Employment)) {
            return null;
        }

        $self = PeopleAccess::isSelf($user, $person);
        $engagements = Engagement::query()->with('entity:id,code,name,annual_leave_days,leave_carry_over_days')->where('person_id', $person->id)
            ->where('status', '!=', EngagementStatus::Ended->value)->get();
        $visible = $engagements->filter(fn (Engagement $e) => $self || TimeOffAccess::isHr($user, $e->entity_id) || TimeOffAccess::isManager($user, $person->id, $e->entity_id));
        if ($visible->isEmpty()) {
            return null;
        }
        $entityIds = $visible->pluck('entity_id')->unique()->values()->all();
        $year = CarbonImmutable::today()->year;

        return [
            'balances' => $visible->unique('entity_id')->map(fn (Engagement $e) => ($b = LeaveBalance::for($person, $e->entity, $year)) === null ? null : [
                'entity' => ['id' => $e->entity->id, 'code' => $e->entity->code, 'name' => $e->entity->name],
                ...$b,
            ])->filter()->values()->all(),
            'requests' => TimeOffRequest::query()->with('person:id,legal_name,preferred_name,user_id')->where('person_id', $person->id)->whereIn('entity_id', $entityIds)
                ->whereDate('end_date', '>=', CarbonImmutable::today()->subMonths(3)->toDateString())
                ->orderByDesc('start_date')->limit(20)->get()
                ->filter(fn (TimeOffRequest $r) => $self || $r->status !== TimeOffStatus::Requested || TimeOffAccess::canDecide($user, $r) || TimeOffAccess::isHr($user, $r->entity_id))
                ->map(fn (TimeOffRequest $r) => self::leaveRow($user, $r))->values()->all(),
            // Where a new request can be made, and by whom.
            'entities' => $visible->filter(fn (Engagement $e) => $self || TimeOffAccess::isHr($user, $e->entity_id))
                ->map(fn (Engagement $e) => ['id' => $e->entity->id, 'code' => $e->entity->code, 'name' => $e->entity->name])->unique('id')->values()->all(),
            'self' => $self,
        ];
    }
}
