<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Context;

class RecordLogout
{
    public function handle(Logout $event): void
    {
        // The session is invalidated right after this event, so remember now
        // whether the logout response should also end the Authentik session.
        if (request()->hasSession() && request()->session()->get('auth_method') === 'authentik') {
            Context::addHidden('sso_logout', true);
        }

        if ($event->user instanceof User) {
            activity('auth')->causedBy($event->user)->performedOn($event->user)->event('logout')->log('logout');
        }
    }
}
