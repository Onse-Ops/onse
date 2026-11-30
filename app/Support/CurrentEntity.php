<?php

namespace App\Support;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The entity picked in the header switcher ("All entities" = null).
 *
 * Stored in the session and re-validated on every read, so a user who loses
 * access to an entity silently falls back to "All entities". It is a viewing
 * filter only — it never grants anything; endpoints still authorise.
 */
final class CurrentEntity
{
    private const KEY = 'current_entity_id';

    public static function get(Request $request): ?Entity
    {
        $user = $request->user();
        $id = $request->hasSession() ? $request->session()->get(self::KEY) : null;

        if (! $user instanceof User || ! is_int($id)) {
            return null;
        }

        if (! $user->access()->can(Permission::EntitiesView, $id)) {
            $request->session()->forget(self::KEY);

            return null;
        }

        return Entity::query()->find($id);
    }

    public static function id(Request $request): ?int
    {
        return self::get($request)?->id;
    }

    public static function set(Request $request, ?Entity $entity): void
    {
        $entity === null
            ? $request->session()->forget(self::KEY)
            : $request->session()->put(self::KEY, $entity->id);
    }
}
