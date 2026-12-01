<?php

namespace App\Audit;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Records a domain action ("posted", "archived", "signed"…) in the activity
 * log. Area, entity and the people concerned come from the subject
 * (AuditScope); model field changes are logged by the models themselves.
 */
final class Audit
{
    /** @param  array<string, mixed>  $properties */
    public static function log(string $event, ?Model $subject = null, array $properties = [], ?User $by = null, ?string $log = null, bool $anonymous = false): void
    {
        // Public pages (signing links) act for someone who is not signed in.
        if (! $anonymous) {
            $by ??= Auth::user() instanceof User ? Auth::user() : null;
        }
        $logger = activity($log ?? 'default')->event($event);
        if ($by !== null) {
            $logger->causedBy($by);
        } elseif ($anonymous) {
            $logger->causedByAnonymous();
        }
        if ($subject !== null) {
            $logger->performedOn($subject);
        }
        if ($properties !== []) {
            $logger->withProperties($properties);
        }
        $logger->log($event);
    }
}
