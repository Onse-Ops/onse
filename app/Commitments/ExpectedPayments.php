<?php

namespace App\Commitments;

use App\Audit\Audit;
use App\Enums\InvoiceStatus;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordCashflow;
use App\Models\Commitment;
use App\Models\ExpectedPayment;
use App\Models\JournalEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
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

    /**
     * A person says it was paid. With `$recordAmount` (in the account's
     * currency) the transaction is recorded too, for accounts no import covers.
     */
    public function markPaid(User $user, ExpectedPayment $payment, CarbonImmutable $paidOn, ?string $note, ?string $recordAmount = null): void
    {
        if ($paidOn->greaterThan(CarbonImmutable::today())) {
            throw new LedgerException(__('The payment date can’t be in the future.'), 'paid_on');
        }
        if ($recordAmount !== null && self::canRecord($user, $payment, $payment->commitment) && app(PaymentMatcher::class)->suggestions(collect([$payment])) !== []) {
            // The inbox has a line that could be it, and books it from there.
            throw self::recordedAnotherWay();
        }
        DB::transaction(function () use ($user, $payment, $paidOn, $note, $recordAmount) {
            $p = $this->resolve($user, $payment, ExpectedPayment::PAID, $paidOn, $note);
            if ($recordAmount !== null) {
                $p->update(['journal_entry_id' => $this->record($user, $p, $paidOn, $recordAmount)->id]);
            }
        });
        // Its line may be here already.
        PaymentMatcher::runAfterCommit([$payment->commitment->money_account_id]);
    }

    /** Recording it here would double what an invoice, a draft or a line books. */
    public static function canRecord(User $user, ExpectedPayment $p, Commitment $c): bool
    {
        return $p->invoice_id === null && ! $c->creates_drafts && $user->can(Permission::FinancePost->value, $c->entity_id) && $p->ownEntry() === null;
    }

    private static function recordedAnotherWay(): LedgerException
    {
        return new LedgerException(__('This payment is recorded another way: through its invoice, its draft or the inbox.'), 'record_amount');
    }

    /** A bank line, a transfer or an invoice books the payment of that day: a draft would double it. */
    public static function bookedElsewhere(Commitment $c, CarbonImmutable $day): bool
    {
        return ExpectedPayment::query()->where('commitment_id', $c->id)->whereDate('due_on', $day->toDateString())
            ->where(fn (Builder $q) => $q->whereNotNull('bank_import_row_id')->orWhereNotNull('wallet_transaction_id')
                ->orWhereNotNull('invoice_id')->orWhereNotNull('journal_entry_id'))
            ->exists();
    }

    private function record(User $user, ExpectedPayment $p, CarbonImmutable $date, string $amount): JournalEntry
    {
        $c = $p->commitment;
        if (! self::canRecord($user, $p, $c)) {
            throw self::recordedAnotherWay();
        }
        try {
            return app(RecordCashflow::class)->handle($c->type === 'income' ? JournalType::Income : JournalType::Expense, [
                'entity_id' => $c->entity_id, 'date' => $date->toDateString(), 'money_account_id' => $c->money_account_id, 'category_id' => $c->category_id,
                'amount' => $amount, 'counterparty_id' => $c->counterparty_id, 'description' => $c->description,
            ], $user, true);
        } catch (LedgerException $e) {
            throw new LedgerException($e->getMessage(), $e->field === 'date' ? 'paid_on' : 'record_amount');
        }
    }

    /** A person picked the line among the suggestions. */
    public function matchLine(User $user, ExpectedPayment $payment, PaymentLine $line): void
    {
        DB::transaction(function () use ($user, $payment, $line) {
            try {
                $p = $this->resolve($user, $payment, ExpectedPayment::PAID, $line->date, null);
                $p->update($line->link());
            } catch (UniqueConstraintViolationException) {
                throw new LedgerException(__('That line already pays another payment.'), 'payment');
            }
        });
    }

    /** The matcher is sure: the line pays it, or confirms what a person said before. */
    public function confirmByLine(ExpectedPayment $payment, PaymentLine $line): void
    {
        try {
            DB::transaction(function () use ($payment, $line) {
                $p = $this->lock($payment);
                if ($p->manual_only || $p->status === ExpectedPayment::SKIPPED || PaymentLine::keyOf($p) !== null) {
                    return;
                }
                $open = $p->status === ExpectedPayment::OPEN;
                $p->update([...$line->link(), ...($open ? ['status' => ExpectedPayment::PAID, 'paid_on' => $line->date->toDateString(), 'resolved_at' => now()] : [])]);
                if ($open) {
                    $this->logMatched($p, $line->date);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Another run took the line a moment earlier.
        }
    }

    /** The commitment's own draft for that day: whatever date it is posted with, it pays this one. */
    public function drafted(Commitment $c, CarbonImmutable $day, JournalEntry $entry): void
    {
        ExpectedPayment::query()->where('commitment_id', $c->id)->whereDate('due_on', $day->toDateString())
            ->where('status', '!=', ExpectedPayment::SKIPPED)->whereNull('journal_entry_id')->update(['journal_entry_id' => $entry->id]);
    }

    /**
     * These entries were reversed: they no longer pay anything. One a person
     * confirmed, or whose line was seen, stays paid.
     *
     * @param  list<int>  $entryIds
     */
    public function releaseEntries(array $entryIds, User $user): void
    {
        foreach (ExpectedPayment::query()->whereIn('journal_entry_id', $entryIds)->orderBy('id')->get() as $payment) {
            $p = $this->lock($payment);
            $only = $p->status === ExpectedPayment::PAID && $p->resolved_by === null && PaymentLine::keyOf($p) === null;
            $p->update(['journal_entry_id' => null, ...($only ? ['status' => ExpectedPayment::OPEN, 'paid_on' => null, 'resolved_at' => null] : [])]);
            if ($only) {
                Audit::log('payment_reopened', $p->commitment, ['due_on' => $p->due_on->toDateString(), 'was' => ExpectedPayment::PAID], $user, 'finance');
            }
        }
    }

    /** The line the matcher took for it was booked as someone else's: it is open again, and other lines may pay it. */
    public function releaseLine(ExpectedPayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $p = $this->lock($payment);
            if ($p->status !== ExpectedPayment::PAID || $p->resolved_by !== null || PaymentLine::keyOf($p) !== PaymentLine::keyOf($payment)) {
                return;
            }
            // Paid in the books too: only the line was wrong.
            $booked = $p->journal_entry_id !== null || $p->invoice?->status === InvoiceStatus::Paid;
            $p->update(['bank_import_row_id' => null, 'wallet_transaction_id' => null, ...($booked ? [] : ['status' => ExpectedPayment::OPEN, 'paid_on' => null, 'resolved_at' => null])]);
            if (! $booked) {
                Audit::log('payment_reopened', $p->commitment, ['due_on' => $p->due_on->toDateString(), 'was' => ExpectedPayment::PAID], log: 'finance', anonymous: true);
            }
        });
    }

    /** Its invoice was paid, or its draft posted. One a person confirmed before only remembers the entry. */
    public function confirmFromBooks(ExpectedPayment $payment, CarbonImmutable $paidOn, ?int $entryId): void
    {
        DB::transaction(function () use ($payment, $paidOn, $entryId) {
            $p = $this->lock($payment);
            if ($p->manual_only || $p->status === ExpectedPayment::SKIPPED) {
                return;
            }
            if ($p->status === ExpectedPayment::PAID) {
                if ($entryId !== null && $p->journal_entry_id === null && $p->invoice_id === null) {
                    $p->update(['journal_entry_id' => $entryId]);
                }

                return;
            }
            $p->update(['status' => ExpectedPayment::PAID, 'paid_on' => $paidOn->toDateString(), 'resolved_at' => now(), 'journal_entry_id' => $entryId]);
            $this->logMatched($p, $paidOn);
        });
    }

    public function linkInvoice(ExpectedPayment $payment, int $invoiceId): bool
    {
        try {
            return DB::transaction(function () use ($payment, $invoiceId) {
                $p = $this->lock($payment);
                // In the books already: the invoice is another cost, or one to sort out by hand. A waiting draft isn't yet.
                $entry = $p->journalEntry;
                if ($entry !== null && ($p->status !== ExpectedPayment::OPEN || $entry->isPosted())) {
                    return false;
                }

                return $p->invoice_id === null && ! $p->manual_only && $p->update(['invoice_id' => $invoiceId]);
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    public function unlinkCancelledInvoices(): void
    {
        ExpectedPayment::query()->whereHas('invoice', fn ($q) => $q->where('status', InvoiceStatus::Cancelled))->update(['invoice_id' => null]);
    }

    private function logMatched(ExpectedPayment $p, CarbonImmutable $paidOn): void
    {
        // Nobody confirmed it: not in the name of whoever ran the import.
        Audit::log('payment_matched', $p->commitment, ['due_on' => $p->due_on->toDateString(), 'paid_on' => $paidOn->toDateString()], log: 'finance', anonymous: true);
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
            $entry = $p->journalEntry;
            // The commitment's own draft paid nothing yet: it keeps waiting.
            $draft = $entry !== null && ! $entry->isPosted() && $p->commitment->creates_drafts;
            if ($entry !== null && ! $draft && ! ($entry->isPosted() && $entry->reversedBy()->exists())) {
                throw new LedgerException(__('A transaction is recorded for this payment. Reverse or delete it first.'), 'payment');
            }
            $was = $p->status;
            // What the matcher found or a person picked was wrong; a mere answer says nothing about the lines.
            $matched = PaymentLine::keyOf($p) !== null || $p->resolved_by === null;
            $p->update([
                'status' => ExpectedPayment::OPEN, 'paid_on' => null, 'note' => null, 'resolved_by' => null, 'resolved_at' => null,
                'bank_import_row_id' => null, 'wallet_transaction_id' => null, 'journal_entry_id' => $draft ? $entry->id : null,
                // A paid invoice is what confirmed it; an open one is still how it is to be paid.
                'invoice_id' => $p->invoice?->status === InvoiceStatus::Issued ? $p->invoice_id : null,
                // Undone on purpose: the matcher must not redo it.
                'manual_only' => $p->manual_only || $matched,
            ]);
            Audit::log('payment_reopened', $p->commitment, ['due_on' => $p->due_on->toDateString(), 'was' => $was], $user, 'finance');
            if ($c !== null) {
                $this->plan($c);
            }
        });
    }

    private function resolve(User $user, ExpectedPayment $payment, string $status, ?CarbonImmutable $paidOn, ?string $note): ExpectedPayment
    {
        return DB::transaction(function () use ($user, $payment, $status, $paidOn, $note) {
            $p = $this->lock($payment);
            if ($p->status !== ExpectedPayment::OPEN) {
                // Two people had the page open: the first answer stands.
                throw new LedgerException(__('Someone already dealt with this payment.'), 'payment');
            }
            $p->update(['status' => $status, 'paid_on' => $paidOn?->toDateString(), 'note' => $note, 'resolved_by' => $user->id, 'resolved_at' => now()]);
            Audit::log($status === ExpectedPayment::PAID ? 'payment_confirmed' : 'payment_skipped', $p->commitment,
                array_filter(['due_on' => $p->due_on->toDateString(), 'paid_on' => $paidOn?->toDateString(), 'note' => $note]), $user, 'finance');

            return $p;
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
