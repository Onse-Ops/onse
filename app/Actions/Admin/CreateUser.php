<?php

namespace App\Actions\Admin;

use App\Actions\Rbac\ReplaceManualRoles;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Adds someone who can sign in, with their roles. The caller checks users.manage. */
final class CreateUser
{
    public function __construct(private readonly ReplaceManualRoles $replaceRoles) {}

    /**
     * @param  array{name: string, email: string, locale: string, is_active: bool}  $data
     * @param  list<array{role_id: int, entity_id?: int|null}>  $assignments
     */
    public function handle(array $data, array $assignments, User $actor): User
    {
        return DB::transaction(function () use ($data, $assignments, $actor) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'locale' => $data['locale'], 'is_active' => $data['is_active']]);
            // An administrator vouches for the address (it may auto-link a person).
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->replaceRoles->handle($user, $assignments, $actor);

            return $user;
        });
    }
}
