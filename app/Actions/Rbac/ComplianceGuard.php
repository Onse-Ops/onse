<?php

namespace App\Actions\Rbac;

use App\Compliance\ComplianceAccess;
use App\Compliance\DirectorAccess;
use App\Enums\Permission;
use App\Enums\RoleSource;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Compliance files hold source-of-funds papers, so managing users is not
 * enough to reach them: nobody hands out compliance access they don't hold
 * themselves, by a role, by what a role contains, by an SSO group, or by
 * taking over the login of someone who has it. Directors get theirs from
 * the officer record: DirectorAccess.
 */
final class ComplianceGuard
{
    private const PERMISSIONS = [Permission::ComplianceView, Permission::ComplianceManage];

    /**
     * Giving a user these roles. What an admin gave them earlier may stay or
     * be narrowed; a role from SSO doesn't count, as it ends with the group.
     *
     * @param  Collection<int, RoleAssignment>  $current
     * @param  Collection<int, array{role_id: int, entity_id: int|null}>  $wanted
     *
     * @throws ValidationException
     */
    public static function checkAssignments(User $actor, Collection $current, Collection $wanted): void
    {
        $roles = Role::query()->whereKey($wanted->pluck('role_id')->merge($current->pluck('role_id'))->unique()->all())->get()->keyBy('id');
        $manual = $current->filter(fn (RoleAssignment $a) => $a->source === RoleSource::Manual);

        foreach ($wanted as $a) {
            foreach (self::within($roles->get($a['role_id'])) as $permission) {
                $had = $manual->contains(fn (RoleAssignment $c) => ($c->entity_id === null || $c->entity_id === $a['entity_id'])
                    && in_array($permission, self::within($roles->get($c->role_id)), true));
                if (! $had && ! $actor->access()->granted($permission, $a['entity_id'])) {
                    throw ValidationException::withMessages(['assignments' => self::message()]);
                }
            }
        }
    }

    /** @throws ValidationException */
    public static function checkMapping(User $actor, Role $role, ?int $entityId): void
    {
        foreach (self::within($role) as $permission) {
            if (! $actor->access()->granted($permission, $entityId)) {
                throw ValidationException::withMessages(['role_id' => self::message()]);
            }
        }
    }

    /**
     * Adding compliance to a role gives it to everyone who has the role,
     * in any company, so it takes the right for all of them.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     *
     * @throws ValidationException
     */
    public static function checkRole(User $actor, array $before, array $after): void
    {
        foreach (self::PERMISSIONS as $permission) {
            if (in_array($permission->value, array_diff($after, $before), true) && ! $actor->access()->granted($permission)) {
                throw ValidationException::withMessages(['permissions' => self::message()]);
            }
        }
    }

    /**
     * Whether $actor holds all the compliance access this account has or
     * would have once active, its own person's papers included. Who can't hand it out can't point the login at
     * another address or switch it on again either.
     */
    public static function covers(User $actor, User $user): bool
    {
        if ($actor->access()->isOwner) {
            return true;
        }
        foreach ($user->roleAssignments()->with('role')->get() as $a) {
            if ($a->role->isOwner()) {
                return false; // everything, though the role stores no permissions
            }
            foreach (self::within($a->role) as $permission) {
                if (! $actor->access()->granted($permission, $a->entity_id)) {
                    return false;
                }
            }
        }
        $person = $user->person()->first();

        return $person === null || (DirectorAccess::mayGrant($actor, $person) && ComplianceAccess::mayOpenTo($actor, $person));
    }

    /** @return list<Permission> */
    private static function within(?Role $role): array
    {
        $held = $role?->permissions() ?? [];

        return array_values(array_filter(self::PERMISSIONS, fn (Permission $p) => in_array($p->value, $held, true)));
    }

    private static function message(): string
    {
        return __('This role gives access to compliance files. Only someone who has that access there, or an owner, can give it.');
    }
}
