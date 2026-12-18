<?php

namespace App\Console\Commands;

use App\Counterparties\CounterpartyDocumentAccess;
use App\Models\CounterpartyDocument;
use App\Models\User;
use App\Notifications\CounterpartyDocumentExpiring;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Daily: warn once about contracts and papers with counterparties that
 * expire in the next 30 days — to those who handle them for that company.
 */
class CounterpartyDocumentRemindersCommand extends Command
{
    public const DAYS_AHEAD = 30;

    protected $signature = 'counterparties:document-reminders';

    protected $description = 'Warn about counterparty contracts that expire soon';

    public function handle(): int
    {
        $expiring = CounterpartyDocument::query()->with(['entity', 'counterparty'])
            // Filed copies of agreements: the agreement's own reminder covers them.
            ->whereNull('agreement_id')
            ->whereNull('expiry_reminded_at')->whereNotNull('expires_on')
            ->whereDate('expires_on', '>=', now()->toDateString())
            ->whereDate('expires_on', '<=', now()->addDays(self::DAYS_AHEAD)->toDateString())
            ->get();

        $users = $expiring->isEmpty() ? collect() : User::query()->humans()->where('is_active', true)->get();
        foreach ($expiring as $document) {
            $handlers = $users->filter(fn (User $u) => CounterpartyDocumentAccess::canManage($u, $document));
            Notification::send($handlers, new CounterpartyDocumentExpiring($document));
            $document->forceFill(['expiry_reminded_at' => now()])->save();
        }

        $this->line("{$expiring->count()} documents expiring.");

        return self::SUCCESS;
    }
}
