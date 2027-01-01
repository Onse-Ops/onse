<?php

namespace App\Console\Commands;

use App\Compliance\Parties;
use App\Enums\Permission;
use App\Models\PersonDocument;
use App\Models\User;
use App\Modules\Module;
use App\Notifications\PersonDocumentExpiring;
use Illuminate\Support\Facades\Notification;

/**
 * Daily: a person's document that expires in the next 30 days is announced
 * once to the person (their own login) and to compliance managers of the
 * companies where the person is an officer or beneficial owner (for a file
 * kept for one company: that company only). A new expiry date re-arms it.
 */
class ComplianceRemindersCommand extends ModuleCommand
{
    public const DAYS_AHEAD = 30;

    protected $signature = 'compliance:reminders';

    protected $description = 'Warn people and compliance managers about ID and compliance documents that expire soon';

    public function module(): Module
    {
        return Module::Compliance;
    }

    public function handle(Parties $parties): int
    {
        $expiring = PersonDocument::query()->with('person.user')
            ->whereNull('expiry_reminded_at')->whereNotNull('expires_on')
            ->whereDate('expires_on', '>=', now()->toDateString())
            ->whereDate('expires_on', '<=', now()->addDays(self::DAYS_AHEAD)->toDateString())
            ->get();

        $users = $expiring->isEmpty() ? collect() : User::query()->humans()->where('is_active', true)->get();
        $sent = 0;
        foreach ($expiring as $document) {
            $person = $document->person;
            $companies = $document->entity_id !== null ? [$document->entity_id] : $parties->entityIdsOf($person->id);

            foreach ($companies as $entityId) {
                $managers = $users->filter(fn (User $u) => $u->id !== $person->user_id && $u->access()->can(Permission::ComplianceManage, $entityId));
                Notification::send($managers, new PersonDocumentExpiring($document, false, $entityId));
                $sent += $managers->count();
            }

            $own = $person->user;
            if ($own !== null && $own->is_active && ! $own->isIntegration() && $person->archived_at === null) {
                $own->notify((new PersonDocumentExpiring($document, true))->locale($own->locale));
                $sent++;
            }

            $document->forceFill(['expiry_reminded_at' => now()])->save();
        }

        $this->line("{$expiring->count()} documents expiring, {$sent} reminders.");

        return self::SUCCESS;
    }
}
