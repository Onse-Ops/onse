<?php

namespace App\Auth;

use App\Actions\Rbac\OwnerGuard;
use App\Audit\Audit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Throwable;

/**
 * The link with which someone sets their password: emailed, or, where email
 * doesn't work, given to the owner to pass on.
 *
 * Whoever holds the link can sign in as that person, so only an owner gets to
 * see one (an owner can already do all that person can), and never one for
 * another owner.
 */
final class PasswordLinks
{
    /** Without a mail server emails only end up in the log. */
    public static function mailWorks(): bool
    {
        $mailer = config('mail.default');

        return is_string($mailer) && $mailer !== '' && config("mail.mailers.{$mailer}.transport") !== 'log';
    }

    /** @return array{sent: bool, link: array{email: string, url: string, minutes: int}|null, error: string|null} */
    public static function send(User $user, User $actor): array
    {
        if (! AuthSettings::localAllowedFor($user->email)) {
            return ['sent' => false, 'link' => null, 'error' => null];
        }

        $error = null;
        if (self::mailWorks()) {
            try {
                $status = Password::sendResetLink(['email' => $user->email]);
                if ($status === Password::RESET_LINK_SENT || $status === Password::RESET_THROTTLED) {
                    // Too soon after the last one: that email is on its way, keep its link valid.
                    $sent = $status === Password::RESET_LINK_SENT;
                    Audit::log('password_link_sent', $user, ['sent' => $sent], $actor);

                    return ['sent' => $sent, 'link' => null, 'error' => $sent ? null : self::text($status)];
                }
                $error = self::text($status);
            } catch (Throwable $e) {
                report($e);
                // Nobody got this one; left behind, it would make the next try wait.
                Password::deleteToken($user);
                $error = __('The email could not be sent.');
            }
        }

        $token = DB::transaction(function () use ($user, $actor) {
            // Not while someone is making them an owner (that drops their link, see RoleAssignment).
            OwnerGuard::lock();

            return $actor->access()->isOwner && ! $user->holdsOwnerRole() && $user->is_active ? Password::createToken($user) : null;
        });
        if ($token === null) {
            Audit::log('password_link_sent', $user, ['sent' => false], $actor);

            return ['sent' => false, 'link' => null, 'error' => $error ?? __('Email is not set up, so the link could not be sent.')];
        }

        Audit::log('password_link_shown', $user, [], $actor);

        return ['sent' => false, 'link' => [
            'email' => $user->email,
            'url' => route('password.reset', ['token' => $token, 'email' => $user->email]),
            'minutes' => (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
        ], 'error' => null];
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }
}
