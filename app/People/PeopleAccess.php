<?php

namespace App\People;

use App\Enums\Permission;
use App\Models\Person;
use App\Models\User;

/**
 * People are entity-scoped through their connections: a user holding
 * people.* in entity X sees persons engaged by, officers of or owners in X.
 */
final class PeopleAccess
{
    public static function can(User $user, Person $person, Permission $permission): bool
    {
        if ($user->can($permission->value)) {
            return true;
        }

        $ids = $user->access()->entityIdsWith($permission) ?? [];

        return array_intersect($ids, $person->relatedEntityIds()) !== [];
    }

    /**
     * May this user approve or reject the person's requested payout details?
     * Never your own, except an owner when nobody else could (a one-person
     * company) or when PAYOUT_SELF_APPROVAL allows it. Such approvals are
     * audited as payout_self_approved.
     */
    public static function canDecidePayout(User $user, Person $person): bool
    {
        if (! self::can($user, $person, Permission::PeopleManage)) {
            return false;
        }

        return ! self::isSelf($user, $person) || self::ownerMaySelfApprove($user, $person);
    }

    private static function ownerMaySelfApprove(User $user, Person $person): bool
    {
        if (! User::query()->owners()->whereKey($user->id)->exists()) {
            return false;
        }
        if (config('onse.payout_self_approval') === true) {
            return true;
        }

        // Only when no other active person could approve it.
        return ! User::query()->humans()->where('is_active', true)->whereKeyNot($user->id)->get()
            ->contains(fn (User $other): bool => self::can($other, $person, Permission::PeopleManage));
    }

    /** The user is this person (employee portal). */
    public static function isSelf(User $user, Person $person): bool
    {
        return $person->user_id !== null && $person->user_id === $user->id;
    }
}
