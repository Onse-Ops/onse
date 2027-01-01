<?php

namespace App\Support;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\Role;
use App\Modules\Modules;

/**
 * Select options shared by the admin screens.
 */
final class AdminOptions
{
    /** @return list<array{id: int, name: string, label: string, isOwner: bool}> */
    public static function roles(): array
    {
        return array_values(Role::query()->orderByDesc('is_system')->orderBy('id')->get()
            ->map(fn (Role $r) => ['id' => $r->id, 'name' => $r->name, 'label' => $r->label, 'isOwner' => $r->isOwner()])
            ->all());
    }

    /** @return list<array{id: int, code: string, name: string}> */
    public static function entities(): array
    {
        return array_values(Entity::query()->orderBy('code')->get(['id', 'code', 'name'])
            ->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name])
            ->all());
    }

    /**
     * Modules that are off and whose permissions the role still holds: the
     * form doesn't show them, but they work again with the module.
     *
     * @return list<string>
     */
    public static function hiddenModulesOf(Role $role): array
    {
        $held = array_filter(array_map(Permission::tryFrom(...), $role->permissions()), fn (?Permission $p) => $p !== null && ! Modules::allow($p));

        return array_values(array_unique(array_map(fn (Permission $p) => (string) $p->module()?->label(), $held)));
    }

    /** @return list<array{group: string, label: string, permissions: list<array{value: string, label: string, globalOnly: bool}>}> */
    public static function permissionCatalogue(): array
    {
        $groups = [];
        foreach (Permission::cases() as $permission) {
            // Of no use while its module is off; roles keep the grants they have.
            if (! Modules::allow($permission)) {
                continue;
            }
            $groups[$permission->group()][] = [
                'value' => $permission->value,
                'label' => $permission->label(),
                'globalOnly' => $permission->isGlobalOnly(),
            ];
        }

        return array_map(
            fn (string $group, array $permissions) => ['group' => $group, 'label' => Permission::groupLabel($group), 'permissions' => $permissions],
            array_keys($groups),
            array_values($groups),
        );
    }
}
