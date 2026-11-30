<?php

namespace App\Actions\Rbac;

use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Keeps the holding from ending up without an owner.
 *
 * Every change that can remove an owner (role edits, deactivation, SSO sync)
 * runs inside a transaction that first takes lock(). Locking the single owner
 * role row serialises all such changes, so two concurrent edits cannot each
 * see "another owner still exists" and both commit.
 */
final class OwnerGuard
{
    /**
     * Take the shared owner lock. Call inside DB::transaction().
     */
    public static function lock(): ?Role
    {
        return Role::query()->where('name', SystemRole::Owner->value)->lockForUpdate()->first();
    }

    public static function activeOwnerExists(): bool
    {
        return User::query()->owners()->where('is_active', true)->exists();
    }

    public static function assertOwnerRemains(): void
    {
        if (! self::activeOwnerExists()) {
            throw ValidationException::withMessages([
                'assignments' => __('At least one active owner must remain.'),
            ]);
        }
    }
}
