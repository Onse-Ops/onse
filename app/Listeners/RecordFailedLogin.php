<?php

namespace App\Listeners;

use Illuminate\Auth\Events\Failed;

class RecordFailedLogin
{
    public function handle(Failed $event): void
    {
        activity('auth')
            ->event('login_failed')
            ->withProperties([
                'method' => 'local',
                'email' => $event->credentials['email'] ?? null,
                'ip' => request()->ip(),
            ])
            ->log('login_failed');
    }
}
