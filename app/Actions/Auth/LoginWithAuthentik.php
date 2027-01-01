<?php

namespace App\Actions\Auth;

use App\Actions\Rbac\SyncSsoRoles;
use App\Auth\AuthentikLoginException;
use App\Enums\RoleSource;
use App\Models\Role;
use App\Models\User;
use App\Modules\Edition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Resolve (link or provision) the local user for an Authentik identity and
 * sync their SSO roles. Does not start the session — the controller does.
 */
final class LoginWithAuthentik
{
    public function __construct(private readonly SyncSsoRoles $syncRoles) {}

    public function handle(SocialiteUser $identity): User
    {
        $sub = (string) $identity->getId();
        $email = mb_strtolower(trim((string) $identity->getEmail()));
        $raw = method_exists($identity, 'getRaw') ? $identity->getRaw() : [];
        $groups = is_array($raw['groups'] ?? null) ? array_values(array_filter($raw['groups'], 'is_string')) : [];
        $emailVerified = filter_var($raw['email_verified'] ?? false, FILTER_VALIDATE_BOOL);

        if ($sub === '') {
            throw new AuthentikLoginException(__('The identity provider did not return a user ID.'));
        }

        return DB::transaction(function () use ($identity, $sub, $email, $groups, $emailVerified) {
            $user = User::query()->humans()->where('authentik_sub', $sub)->first()
                ?? $this->linkByEmail($sub, $email, $emailVerified)
                ?? $this->provision($identity, $sub, $email);

            if (! $user->is_active) {
                throw new AuthentikLoginException(__('Your account is deactivated. Contact an administrator.'));
            }

            $this->refreshProfile($user, $identity, $email);

            if (config('onse.authentik.group_sync')) {
                $this->syncRoles->handle($user, $groups);
            }

            return $user;
        });
    }

    private function linkByEmail(string $sub, string $email, bool $emailVerified): ?User
    {
        if ($email === '') {
            return null;
        }

        $user = User::query()->humans()->where('email', $email)->first();

        if ($user === null) {
            return null;
        }

        if ($user->authentik_sub !== null) {
            // Same email, different Authentik identity: refuse rather than hijack.
            throw new AuthentikLoginException(__('This email is already linked to another SSO identity.'));
        }

        if (config('onse.authentik.require_verified_email') && ! $emailVerified) {
            throw new AuthentikLoginException(__('Your email address is not verified in the identity provider.'));
        }

        $user->forceFill(['authentik_sub' => $sub, 'email_verified_at' => $user->email_verified_at ?? now()])->save();

        return $user;
    }

    private function provision(SocialiteUser $identity, string $sub, string $email): User
    {
        if (! config('onse.authentik.auto_provision')) {
            throw new AuthentikLoginException(__('No account exists for you yet. Ask an administrator to invite you.'));
        }

        if ($email === '') {
            throw new AuthentikLoginException(__('The identity provider did not return an email address.'));
        }

        $user = new User([
            'name' => $this->displayName($identity, $email),
            'email' => $email,
            'locale' => config('app.locale'),
        ]);
        $user->forceFill(['authentik_sub' => $sub, 'email_verified_at' => now()])->save();

        $defaultRole = config('onse.authentik.default_role') ?? Edition::current()->ssoDefaultRole();
        if (filled($defaultRole) && ($role = Role::findByName($defaultRole)) && ! $role->isOwner()) {
            $user->assignRole($role, null, RoleSource::Manual);
        }

        return $user;
    }

    /**
     * Keep name and email in step with the identity provider, which is the
     * source of truth for SSO-linked accounts.
     */
    private function refreshProfile(User $user, SocialiteUser $identity, string $email): void
    {
        $name = $this->displayName($identity, $email);

        if ($name !== '' && $name !== $user->name) {
            $user->name = $name;
        }

        if ($email !== '' && $email !== $user->email && ! User::query()->where('email', $email)->whereKeyNot($user->id)->exists()) {
            $user->email = $email;
        }

        $user->save();
    }

    private function displayName(SocialiteUser $identity, string $email): string
    {
        $name = trim((string) ($identity->getName() ?: $identity->getNickname()));

        return $name !== '' ? Str::limit($name, 255, '') : Str::before($email, '@');
    }
}
