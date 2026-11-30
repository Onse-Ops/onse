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

    /** The user is this person (employee portal). */
    public static function isSelf(User $user, Person $person): bool
    {
        return $person->user_id !== null && $person->user_id === $user->id;
    }
}
