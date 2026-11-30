<?php

namespace App\Actions\Rbac;

use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * Human-readable snapshot of a user's assignments for the audit log.
 */
final class RoleAssignmentDiff
{
    /**
     * @param  Collection<int, RoleAssignment>  $assignments
     * @return list<string>
     */
    public static function describe(Collection $assignments): array
    {
        return array_values($assignments
            ->loadMissing(['role', 'entity'])
            ->map(fn (RoleAssignment $a) => $a->role->name.'@'.($a->entity->code ?? '*'))
            ->sort()
            ->all());
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    public static function log(User $user, string $source, array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }

        activity('rbac')
            ->performedOn($user)
            ->event('roles_changed')
            ->withProperties([
                'source' => $source,
                'old' => $before,
                'new' => $after,
            ])
            ->log('roles_changed');
    }
}
