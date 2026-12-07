<?php

namespace App\People\TimeOff;

use App\Enums\EngagementStatus;
use App\Enums\Permission;
use App\Enums\TimeOffType;
use App\Models\Engagement;
use App\Models\TimeOffRequest;
use App\Models\User;
use App\People\PeopleAccess;
use Illuminate\Support\Collection;

/**
 * Who decides time off: the person's manager in that company (from their
 * engagement), and HR (people.manage there) when there is no manager or as
 * a backup. Nobody decides their own, except an owner nobody else could.
 */
final class TimeOffAccess
{
    /** Is the user (as a person) the manager of this person in this company? */
    public static function isManager(User $user, int $personId, int $entityId): bool
    {
        $me = $user->person?->id;

        return $me !== null && $me !== $personId && Engagement::query()->where('person_id', $personId)->where('entity_id', $entityId)
            ->where('manager_person_id', $me)->where('status', '!=', EngagementStatus::Ended->value)->exists();
    }

    public static function isHr(User $user, int $entityId): bool
    {
        return $user->can(Permission::PeopleManage->value, $entityId);
    }

    public static function canDecide(User $user, TimeOffRequest $request): bool
    {
        $request->loadMissing('person');
        if (! PeopleAccess::isSelf($user, $request->person)) {
            return self::isManager($user, $request->person_id, $request->entity_id) || self::isHr($user, $request->entity_id);
        }

        return $user->access()->isOwner && self::approvers($request, $user)->isEmpty();
    }

    /** May see the kind of leave and its note (others see "Away"). Sick leave: the person and HR only. */
    public static function seesDetails(User $user, TimeOffRequest $request): bool
    {
        $request->loadMissing('person');
        if (PeopleAccess::isSelf($user, $request->person) || self::isHr($user, $request->entity_id)) {
            return true;
        }

        return $request->type !== TimeOffType::Sick && self::isManager($user, $request->person_id, $request->entity_id);
    }

    /**
     * Who is asked to decide: the manager(s), else HR in that company.
     *
     * @return Collection<int, User>
     */
    public static function approvers(TimeOffRequest $request, ?User $except = null): Collection
    {
        $request->loadMissing('person');
        $skip = array_filter([$except?->id, $request->person->user_id]);
        $managerPersons = Engagement::query()->where('person_id', $request->person_id)->where('entity_id', $request->entity_id)
            ->where('status', '!=', EngagementStatus::Ended->value)->whereNotNull('manager_person_id')->pluck('manager_person_id');
        $managers = User::query()->humans()->where('is_active', true)->whereNotIn('id', $skip)
            ->whereHas('person', fn ($q) => $q->whereIn('id', $managerPersons))->get();
        if ($managers->isNotEmpty()) {
            return $managers;
        }

        return User::query()->humans()->where('is_active', true)->whereNotIn('id', $skip)->get()
            ->filter(fn (User $u) => self::isHr($u, $request->entity_id))->values();
    }
}
