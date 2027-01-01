<?php

namespace App\Console\Commands;

use App\Enums\AgreementStatus;
use App\Enums\Permission;
use App\Models\Agreement;
use App\Models\AgreementSigner;
use App\Models\User;
use App\Modules\Module;
use App\Notifications\AgreementUpdated;
use App\People\Signing;
use Illuminate\Support\Facades\Notification;

/**
 * Daily: remind pending signers (every 3 days) and warn agreement managers
 * about agreements expiring in the next 30 days (once).
 */
class AgreementRemindersCommand extends ModuleCommand
{
    protected $signature = 'agreements:reminders';

    protected $description = 'Remind pending signers and warn about expiring agreements';

    public function module(): Module
    {
        return Module::Agreements;
    }

    public function handle(Signing $signing): int
    {
        $signers = AgreementSigner::query()->with('agreement.entity')->where('status', 'pending')
            ->whereHas('agreement', fn ($q) => $q->whereIn('status', [AgreementStatus::Sent->value, AgreementStatus::PartiallySigned->value]))
            ->where(fn ($q) => $q->whereNull('reminded_at')->orWhere('reminded_at', '<=', now()->subDays(3)))
            ->where('updated_at', '<=', now()->subDays(3))
            ->get();
        foreach ($signers as $signer) {
            $signing->remind($signer);
        }

        $expiring = Agreement::query()->with('entity')->where('status', AgreementStatus::Signed)
            ->whereNull('expiry_reminded_at')->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', now()->addDays(30)->toDateString())
            ->whereDate('expiry_date', '>=', now()->toDateString())
            ->get();
        foreach ($expiring as $agreement) {
            $managers = User::query()->humans()->where('is_active', true)->get()->filter(fn (User $u) => $u->can(Permission::AgreementsManage->value, $agreement->entity_id));
            Notification::send($managers, new AgreementUpdated($agreement, 'expiring', route('people.agreements.show', $agreement)));
            $agreement->forceFill(['expiry_reminded_at' => now()])->save();
        }

        $this->line("Reminded {$signers->count()} signers; {$expiring->count()} agreements expiring.");

        return self::SUCCESS;
    }
}
