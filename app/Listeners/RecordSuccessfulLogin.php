<?php

namespace App\Listeners;

use App\Compliance\ComplianceAccess;
use App\Compliance\DirectorAccess;
use App\Models\Person;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

class RecordSuccessfulLogin
{
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $user = $event->user;
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        // Connect the login to the person record with the same email, so the
        // employee portal works without manual linking - only for a verified
        // address (a self-edited email clears verification), and only when
        // exactly one unlinked person matches.
        if ($user->email_verified_at !== null && $user->person()->doesntExist()) {
            DB::transaction(fn () => $this->link($user));
        }

        activity('auth')
            ->causedBy($user)
            ->performedOn($user)
            ->event('login')
            ->withProperties(['method' => Context::get('auth_method', 'local'), 'ip' => request()->ip()])
            ->log('login');
    }

    private function link(User $user): void
    {
        $matches = Person::query()->whereNull('user_id')->whereNull('archived_at')
            ->whereRaw('lower(email) = ?', [mb_strtolower($user->email)])->lockForUpdate()->limit(2)->get();
        $person = $matches->count() === 1 ? $matches->first() : null;
        // Not a director, whose login would handle the company's compliance
        // files, nor someone with such files of their own: whoever edits the
        // email would open them. Someone with that access links these.
        if ($person !== null && DirectorAccess::mayGrant($user, $person) && ComplianceAccess::mayOpenTo($user, $person)) {
            $person->forceFill(['user_id' => $user->id])->saveQuietly();
            activity('people')->causedBy($user)->performedOn($person)->event('login_linked')
                ->withProperties(['user_id' => $user->id, 'email' => $user->email])->log('login_linked');
        }
    }
}
