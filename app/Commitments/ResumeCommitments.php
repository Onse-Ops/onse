<?php

namespace App\Commitments;

use App\Models\Commitment;
use App\Models\ExpectedPayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Turning commitments on again after a break: go on from today, without the
 * months of drafts and the urgent emails the daily runs would catch up with.
 * What fell due before stays on the calendar for people to answer.
 */
final class ResumeCommitments
{
    public function __construct(private readonly ExpectedPayments $expected) {}

    public function handle(): void
    {
        $today = CarbonImmutable::today();

        DB::transaction(function () use ($today) {
            foreach (Commitment::query()->where('is_active', true)->orderBy('id')->lockForUpdate()->get() as $c) {
                // Before it moves on, like the daily run: a payment due just now may still be waiting.
                $this->expected->plan($c);
                Schedule::skipTo($c, $today);
                Schedule::finishIfPastEnd($c);
                $c->save();
            }

            // Their last day passed during the break; one that is still ahead is worth an email.
            ExpectedPayment::query()->with('commitment')->where('status', ExpectedPayment::OPEN)->whereNull('urgent_notified_at')
                ->whereDate('due_on', '<', $today->toDateString())->get()
                ->filter(fn (ExpectedPayment $p) => PaymentAlerts::urgentFrom($p)->lessThan($today))
                ->each(fn (ExpectedPayment $p) => $p->forceFill(['urgent_notified_at' => now()])->save());
        });
    }
}
