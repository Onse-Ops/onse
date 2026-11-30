<?php

namespace App\Authorization;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Wires the permission catalogue into Laravel's Gate, so the usual tools work:
 * $user->can('finance.post', $entity), the `can:` middleware, @can, policies.
 */
final class GateRegistrar
{
    public static function register(): void
    {
        // Owners pass every check, including policy abilities.
        Gate::before(function (User $user) {
            return $user->access()->isOwner ? true : null;
        });

        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, function (User $user, Entity|int|null $entity = null) use ($permission) {
                return $user->access()->can($permission, $entity);
            });
        }
    }
}
