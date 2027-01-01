<?php

namespace App\Actions\Rbac;

use App\Enums\RoleSource;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replace the roles an admin granted a user in the app. SSO-derived
 * assignments are left alone — they belong to Authentik.
 */
final class ReplaceManualRoles
{
    /**
     * @param  list<array{role_id: int, entity_id?: int|null}>  $assignments
     * @param  User|null  $actor  who is making the change; only owners may grant
     *                            or remove the owner role, and compliance access
     *                            takes holding it (null = system/console)
     */
    public function handle(User $user, array $assignments, ?User $actor = null): void
    {
        $wanted = collect($assignments)
            ->map(fn (array $a) => ['role_id' => (int) $a['role_id'], 'entity_id' => isset($a['entity_id']) ? (int) $a['entity_id'] : null])
            ->unique(fn (array $a) => $a['role_id'].':'.($a['entity_id'] ?? '*'))
            ->values();

        DB::transaction(function () use ($user, $wanted, $actor) {
            $owner = OwnerGuard::lock();

            if ($owner && $wanted->contains(fn (array $a) => $a['role_id'] === $owner->id && $a['entity_id'] !== null)) {
                throw ValidationException::withMessages([
                    'assignments' => __('The owner role can only be granted for all entities.'),
                ]);
            }

            $current = $user->roleAssignments()->get();
            $hadManualOwner = $owner && $current->contains(fn ($a) => $a->role_id === $owner->id && $a->source === RoleSource::Manual);
            $wantsOwner = $owner && $wanted->contains(fn (array $a) => $a['role_id'] === $owner->id);

            if ($hadManualOwner !== $wantsOwner && $actor !== null && ! $actor->access()->isOwner) {
                throw ValidationException::withMessages([
                    'assignments' => __('Only an owner can grant or remove the owner role.'),
                ]);
            }

            if ($actor !== null) {
                ComplianceGuard::checkAssignments($actor, $current, $wanted);
            }

            $before = RoleAssignmentDiff::describe($current);

            $user->roleAssignments()->where('source', RoleSource::Manual)->delete();

            foreach ($wanted as $assignment) {
                $user->roleAssignments()->create([...$assignment, 'source' => RoleSource::Manual]);
            }

            // Only a change to an owner (role removed, or deactivated by the
            // caller just before this) can leave the holding without one.
            $wasOwner = $owner && $current->contains(fn ($a) => $a->role_id === $owner->id && $a->entity_id === null);
            if ($wasOwner) {
                OwnerGuard::assertOwnerRemains();
            }

            $user->flushAccess();

            RoleAssignmentDiff::log($user, RoleSource::Manual->value, $before, RoleAssignmentDiff::describe($user->roleAssignments()->get()));
        });
    }
}
