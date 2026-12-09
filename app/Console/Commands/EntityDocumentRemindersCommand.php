<?php

namespace App\Console\Commands;

use App\Enums\EntityStatus;
use App\Enums\Permission;
use App\Models\EntityDocument;
use App\Models\User;
use App\Notifications\EntityDocumentExpiring;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Daily: warn each company's managers once about documents (licences,
 * register extracts…) that expire in the next 30 days.
 */
class EntityDocumentRemindersCommand extends Command
{
    public const DAYS_AHEAD = 30;

    protected $signature = 'entities:document-reminders';

    protected $description = 'Warn company managers about documents that expire soon';

    public function handle(): int
    {
        $expiring = EntityDocument::query()->with('entity')
            ->whereNull('expiry_reminded_at')->whereNotNull('expires_on')
            ->whereDate('expires_on', '>=', now()->toDateString())
            ->whereDate('expires_on', '<=', now()->addDays(self::DAYS_AHEAD)->toDateString())
            ->whereHas('entity', fn ($q) => $q->where('status', '<>', EntityStatus::Liquidated->value))
            ->get();

        $users = $expiring->isEmpty() ? collect() : User::query()->humans()->where('is_active', true)->get();
        foreach ($expiring as $document) {
            $managers = $users->filter(fn (User $u) => $u->can(Permission::EntitiesManage->value, $document->entity_id));
            Notification::send($managers, new EntityDocumentExpiring($document));
            $document->forceFill(['expiry_reminded_at' => now()])->save();
        }

        $this->line("{$expiring->count()} documents expiring.");

        return self::SUCCESS;
    }
}
