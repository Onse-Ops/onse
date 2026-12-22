<?php

namespace App\Commitments;

use App\Audit\Audit;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Models\Commitment;
use App\Models\ExpectedPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The only writer of expected_payments. */
final class ExpectedPayments
{
    /** How far ahead dates are laid out. */
    public const HORIZON_DAYS = 60;

    /** A commitment entered with an old date doesn't dig up years of payments. */
    private const LOOKBACK_DAYS = 30;

    /**
     * Lay out a commitment's dates: add missing ones, bring open ones still
     * ahead in line with it and drop those it no longer has. Past and
     * confirmed ones are history and stay. Call it before the commitment
     * moves on to its next date, in a transaction holding its row lock.
     *
     * @param  CarbonImmutable|null  $stoodAt  its next date before an edit; null = not edited
     */
    public function plan(Commitment $c, ?CarbonImmutable $stoodAt = null): void
    {
        $today = CarbonImmutable::today();
        // The daily run already moved on from today: today's payment is still due, though no longer among its dates.
        $movedOn = ($stoodAt ?? $c->next_date)->greaterThan($today);
        $dates = [];
        if ($c->is_active) {
            $floor = $today->subDays(self::LOOKBACK_DAYS);
            foreach (Schedule::until($c, $today->addDays(self::HORIZON_DAYS)) as $d) {
                if ($d->greaterThanOrEqualTo($floor)) {
                    $dates[$d->toDateString()] = $d;
                }
            }
        }

        DB::transaction(function () use ($c, $dates, $today, $movedOn) {
            $existing = ExpectedPayment::query()->where('commitment_id', $c->id)->lockForUpdate()->get()
                ->keyBy(fn (ExpectedPayment $p) => $p->due_on->toDateString());
            foreach ($existing as $day => $p) {
                if ($p->status !== ExpectedPayment::OPEN || $p->due_on->lessThan($today)) {
                    continue;
                }
                if (isset($dates[$day])) {
                    $p->update(['amount' => $c->amount, 'currency_code' => $c->currency()]);
                } elseif (! $movedOn || $p->due_on->greaterThan($today)) {
                    $p->delete();
                }
            }
            foreach (array_diff_key($dates, $existing->all()) as $d) {
                ExpectedPayment::query()->create(['commitment_id' => $c->id, 'due_on' => $d->toDateString(), 'amount' => $c->amount, 'currency_code' => $c->currency()]);
            }
        });
    }

    /** One that fails is reported and left for the next run; the others go on. */
    public function planAll(): void
    {
        foreach (Commitment::query()->where('is_active', true)->orderBy('id')->pluck('id') as $id) {
            try {
                DB::transaction(function () use ($id) {
                    // Locked: someone may be saving it right now.
                    $c = $this->lockCommitment($id);
                    if ($c !== null && $c->is_active) {
                        $this->plan($c);
                    }
                });
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** Whoever records money in the company, and whoever looks after the commitment. */
    public static function canResolve(User $user, Commitment $c): bool
    {
        return $user->can(Permission::FinancePost->value, $c->entity_id) || $c->responsibles()->whereKey($user->id)->exists();
    }

    public function markPaid(User $user, ExpectedPayment $payment, CarbonImmutable $paidOn, ?string $note): void
    {
        if ($paidOn->greaterThan(CarbonImmutable::today())) {
            throw new LedgerException(__('The payment date can’t be in the future.'), 'paid_on');
        }
        $this->resolve($user, $payment, ExpectedPayment::PAID, $paidOn, $note);
    }

    public function skip(User $user, ExpectedPayment $payment, ?string $note): void
    {
        $this->resolve($user, $payment, ExpectedPayment::SKIPPED, null, $note);
    }

    /** Undo a confirmation or a skip. One still ahead that the commitment no longer has goes away. */
    public function reopen(User $user, ExpectedPayment $payment): void
    {
        DB::transaction(function () use ($user, $payment) {
            // The commitment first, as when saving it.
            $c = $this->lockCommitment($payment->commitment_id);
            $p = $this->lock($payment);
            if ($p->status === ExpectedPayment::OPEN) {
                return;
            }
            $was = $p->status;
            $p->update(['status' => ExpectedPayment::OPEN, 'paid_on' => null, 'note' => null, 'resolved_by' => null, 'resolved_at' => null]);
            Audit::log('payment_reopened', $p->commitment, ['due_on' => $p->due_on->toDateString(), 'was' => $was], $user, 'finance');
            if ($c !== null) {
                $this->plan($c);
            }
        });
    }

    private function resolve(User $user, ExpectedPayment $payment, string $status, ?CarbonImmutable $paidOn, ?string $note): void
    {
        DB::transaction(function () use ($user, $payment, $status, $paidOn, $note) {
            $p = $this->lock($payment);
            if ($p->status !== ExpectedPayment::OPEN) {
                // Two people had the page open: the first answer stands.
                throw new LedgerException(__('Someone already dealt with this payment.'), 'payment');
            }
            $p->update(['status' => $status, 'paid_on' => $paidOn?->toDateString(), 'note' => $note, 'resolved_by' => $user->id, 'resolved_at' => now()]);
            Audit::log($status === ExpectedPayment::PAID ? 'payment_confirmed' : 'payment_skipped', $p->commitment,
                array_filter(['due_on' => $p->due_on->toDateString(), 'paid_on' => $paidOn?->toDateString(), 'note' => $note]), $user, 'finance');
        });
    }

    private function lockCommitment(int $id): ?Commitment
    {
        return Commitment::query()->with('moneyAccount')->whereKey($id)->lockForUpdate()->first();
    }

    private function lock(ExpectedPayment $payment): ExpectedPayment
    {
        return ExpectedPayment::query()->with('commitment')->whereKey($payment->id)->lockForUpdate()->firstOrFail();
    }
}
