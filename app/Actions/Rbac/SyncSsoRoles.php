<?php

namespace App\Actions\Rbac;

use App\Enums\RoleSource;
use App\Models\SsoGroupMapping;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Make a user's SSO-sourced role assignments match their Authentik groups.
 * Group names are compared case-insensitively.
 *
 * Exception: if the sync would leave the holding with no active owner (the
 * last owner left the group, or the IdP stopped sending `groups`), the user's
 * SSO owner assignment is kept and the event is audited, so nobody is locked
 * out of administration. Remove it deliberately in the app once another
 * owner exists.
 */
final class SyncSsoRoles
{
    /**
     * @param  list<string>  $groups
     */
    public function handle(User $user, array $groups): void
    {
        $groups = array_values(array_unique(array_map(fn ($g) => mb_strtolower(trim((string) $g)), $groups)));

        $wanted = SsoGroupMapping::query()
            ->get()
            ->filter(fn (SsoGroupMapping $m) => in_array(mb_strtolower($m->group), $groups, true))
            ->map(fn (SsoGroupMapping $m) => ['role_id' => $m->role_id, 'entity_id' => $m->entity_id])
            ->unique(fn (array $a) => $a['role_id'].':'.($a['entity_id'] ?? '*'))
            ->values();

        DB::transaction(function () use ($user, $wanted) {
            $owner = OwnerGuard::lock();
            $current = $user->roleAssignments()->get();
            $before = RoleAssignmentDiff::describe($current);

            $user->roleAssignments()->where('source', RoleSource::Sso)->delete();

            foreach ($wanted as $assignment) {
                $user->roleAssignments()->create([...$assignment, 'source' => RoleSource::Sso]);
            }

            $hadSsoOwner = $owner && $current->contains(fn ($a) => $a->role_id === $owner->id && $a->entity_id === null && $a->source === RoleSource::Sso);

            if ($hadSsoOwner && ! OwnerGuard::activeOwnerExists()) {
                $user->roleAssignments()->create(['role_id' => $owner->id, 'entity_id' => null, 'source' => RoleSource::Sso]);

                activity('rbac')->performedOn($user)->event('owner_retained')
                    ->withProperties(['reason' => 'last active owner; SSO groups no longer grant owner'])
                    ->log('owner_retained');
            }

            $user->flushAccess();

            RoleAssignmentDiff::log($user, RoleSource::Sso->value, $before, RoleAssignmentDiff::describe($user->roleAssignments()->get()));
        });
    }
}
