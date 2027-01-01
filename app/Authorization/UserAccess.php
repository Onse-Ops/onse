<?php

namespace App\Authorization;

use App\Compliance\ComplianceSettings;
use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\Integration;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use Illuminate\Support\Facades\DB;

/**
 * Resolved permissions of one user, loaded with a single query.
 *
 * Rules:
 * - A global owner assignment grants everything.
 * - A global assignment grants its role's permissions in every entity.
 * - An entity assignment grants its role's permissions in that entity only,
 *   and never grants global-only permissions (users.manage, audit.view…).
 * - Inactive users have no permissions at all.
 * - An integration's service user holds only what its abilities map to, in
 *   its entities (or all of them); never through roles, never owner.
 * - A person who is an active director of a company handles its compliance
 *   files (and sees the company), unless Settings → Compliance turns it off:
 *   granted by the officer record, not by a role, and gone when it ends.
 * - Permissions of a module that is off are held by nobody, owners included.
 *   The grants stay stored and count again when it is turned on; only
 *   `granted()` looks at them regardless.
 */
final class UserAccess
{
    /**
     * @param  array<string, true>  $global
     * @param  array<int, array<string, true>>  $byEntity
     */
    private function __construct(
        public readonly bool $isOwner,
        private readonly array $global,
        private readonly array $byEntity,
    ) {}

    public static function for(User $user): self
    {
        if (! $user->is_active || ! $user->exists) {
            return new self(false, [], []);
        }
        if ($user->isIntegration()) {
            return self::forIntegration($user);
        }

        $rows = DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->leftJoin('role_permissions', 'role_permissions.role_id', '=', 'roles.id')
            ->where('role_assignments.user_id', $user->id)
            ->get(['roles.name as role', 'role_assignments.entity_id', 'role_permissions.permission']);

        $isOwner = false;
        $global = [];
        $byEntity = [];

        foreach ($rows as $row) {
            $entityId = $row->entity_id === null ? null : (int) $row->entity_id;

            if ($row->role === SystemRole::Owner->value && $entityId === null) {
                $isOwner = true;
            }

            if ($row->permission === null) {
                continue;
            }

            if ($entityId === null) {
                $global[$row->permission] = true;
            } elseif (! Permission::tryFrom($row->permission)?->isGlobalOnly()) {
                $byEntity[$entityId][$row->permission] = true;
            }
        }

        foreach (self::directorships($user) as $entityId) {
            foreach (self::DIRECTOR_PERMISSIONS as $permission) {
                $byEntity[$entityId][$permission->value] = true;
            }
        }

        return new self($isOwner, $global, $byEntity);
    }

    /** What an active director holds in their own company. */
    public const DIRECTOR_PERMISSIONS = [Permission::EntitiesView, Permission::ComplianceView, Permission::ComplianceManage];

    /**
     * Companies where the user's person is an active director today.
     *
     * @return list<int>
     */
    private static function directorships(User $user): array
    {
        if (! Modules::on(Module::Compliance) || ! ComplianceSettings::directorsManage()) {
            return [];
        }
        $today = now()->toDateString();

        $ids = DB::table('entity_officers')
            ->join('persons', 'persons.id', '=', 'entity_officers.person_id')
            ->where('persons.user_id', $user->id)
            ->whereNull('persons.archived_at')
            ->where('entity_officers.role', OfficerRole::Director->value)
            ->whereDate('entity_officers.effective_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('entity_officers.effective_to')->orWhereDate('entity_officers.effective_to', '>=', $today))
            ->distinct()->pluck('entity_officers.entity_id')->all();

        return array_values(array_map(intval(...), $ids));
    }

    private static function forIntegration(User $user): self
    {
        $integration = Integration::query()->where('user_id', $user->id)->first();
        if ($integration === null || $integration->isRevoked()) {
            return new self(false, [], []);
        }
        $permissions = [];
        foreach ($integration->abilityList() as $ability) {
            foreach ($ability->permissions() as $p) {
                $permissions[$p->value] = true;
            }
        }
        $entityIds = $integration->entityIds();
        if ($entityIds === null) {
            return new self(false, $permissions, []);
        }
        $scoped = array_filter($permissions, fn ($v, string $p) => ! Permission::from($p)->isGlobalOnly(), ARRAY_FILTER_USE_BOTH);

        return new self(false, [], array_fill_keys($entityIds, $scoped));
    }

    /**
     * Check a permission globally (no entity) or within one entity.
     */
    public function can(Permission $permission, Entity|int|null $entity = null): bool
    {
        return Modules::allow($permission) && $this->granted($permission, $entity);
    }

    /**
     * Whether the permission was given to the user, even if its module is off
     * now. Only for deciding what they may hand out to others: such a grant
     * takes effect when the module is turned on. Never for access.
     */
    public function granted(Permission $permission, Entity|int|null $entity = null): bool
    {
        if ($this->isOwner || isset($this->global[$permission->value])) {
            return true;
        }

        if ($entity === null) {
            return false;
        }

        $entityId = $entity instanceof Entity ? $entity->id : $entity;

        return isset($this->byEntity[$entityId][$permission->value]);
    }

    /**
     * Whether the user holds the permission globally or in at least one entity
     * (used to decide which navigation sections to show).
     */
    public function canAnywhere(Permission $permission): bool
    {
        if ($this->can($permission)) {
            return true;
        }
        if (! Modules::allow($permission)) {
            return false;
        }

        foreach ($this->byEntity as $permissions) {
            if (isset($permissions[$permission->value])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Entity IDs the permission applies to, or null meaning "all entities".
     *
     * @return list<int>|null
     */
    public function entityIdsWith(Permission $permission): ?array
    {
        if ($this->can($permission)) {
            return null;
        }
        if (! Modules::allow($permission)) {
            return [];
        }

        $ids = [];
        foreach ($this->byEntity as $entityId => $permissions) {
            if (isset($permissions[$permission->value])) {
                $ids[] = $entityId;
            }
        }

        return $ids;
    }

    /**
     * Flat map for the frontend: permission => true when held anywhere.
     *
     * @return array<string, bool>
     */
    public function toNavigationFlags(): array
    {
        $flags = [];
        foreach (Permission::cases() as $permission) {
            $flags[$permission->value] = $this->canAnywhere($permission);
        }

        return $flags;
    }
}
