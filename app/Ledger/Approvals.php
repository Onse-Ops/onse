<?php

namespace App\Ledger;

use App\Enums\AccountType;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PostingRule;
use App\Models\User;
use App\Notifications\ExpenseAwaitingApproval;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Approval rule (PRD §5.4): an entry above the entity's threshold (in its
 * functional currency) is posted only by a second person with
 * finance.approve, who neither created nor last edited it. What is measured:
 * - expenses and manual journals: debits on expense accounts;
 * - value updates: how much less is owned or more is owed, whichever account
 *   takes the other side, except the first value of something new;
 * - intercompany: money leaving the entity (credits on its money accounts),
 *   so only the sending side of a pair is held — and since the pair posts
 *   together, holding the sender keeps both entries as drafts.
 * Automation never self-approves: it leaves a draft and asks the approvers.
 * - by posting rule: as a manual journal, and the rule may set its own limit
 *   on the entry's total (0 = always a second person).
 * Payroll has its own approval step.
 */
final class Approvals
{
    private const COVERED = [JournalType::Expense, JournalType::Manual, JournalType::Intercompany, JournalType::Rule, JournalType::Value];

    public function needsApproval(JournalEntry $entry): bool
    {
        if (! in_array($entry->type, self::COVERED, true)) {
            return false;
        }
        if ($entry->type === JournalType::Rule && $this->aboveRuleLimit($entry)) {
            return true;
        }
        $threshold = $entry->entity()->value('expense_approval_threshold');
        if ($threshold === null) {
            return false;
        }

        return $this->measured($entry)->isGreaterThan((string) $threshold);
    }

    /** The limit as the rule has it now, not as it was when the draft was made. */
    private function aboveRuleLimit(JournalEntry $entry): bool
    {
        $limit = PostingRule::query()->whereKey((int) ($entry->meta['rule_id'] ?? 0))->first()?->approval_limit;

        return $limit !== null && $entry->lines()->get()
            ->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit), BigDecimal::zero())
            ->isGreaterThan($limit);
    }

    /** The functional amount the threshold is compared with (see class doc). */
    private function measured(JournalEntry $entry): BigDecimal
    {
        $lines = $entry->lines()->with(['account:id,type', 'account.moneyAccount:id,gl_account_id'])->get();

        if ($entry->type === JournalType::Intercompany) {
            return $lines
                ->filter(fn (JournalLine $l) => $l->account->moneyAccount !== null)
                ->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->credit), BigDecimal::zero());
        }

        if ($entry->type === JournalType::Value) {
            return ($entry->meta['first'] ?? false) ? BigDecimal::zero() : $lines
                ->filter(fn (JournalLine $l) => $l->gl_account_id === (int) ($entry->meta['account_id'] ?? 0))
                ->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->credit), BigDecimal::zero());
        }

        return $lines
            ->filter(fn (JournalLine $l) => $l->account->type === AccountType::Expense)
            ->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit), BigDecimal::zero());
    }

    public function canApprove(JournalEntry $entry, ?User $user): bool
    {
        return $user !== null
            && $user->id !== $entry->created_by
            && $user->id !== $entry->last_edited_by
            && $user->can(Permission::FinanceApprove->value, $entry->entity_id);
    }

    /** Throws unless $user may post $entry. */
    public function assertCanPost(JournalEntry $entry, ?User $user): void
    {
        if ($this->needsApproval($entry) && ! $this->canApprove($entry, $user)) {
            throw new LedgerException(match ($entry->type) {
                JournalType::Intercompany => __('This transfer is above the approval limit: someone else with approval rights must post it.'),
                JournalType::Rule, JournalType::Value => __('This entry is above the approval limit: someone else with approval rights must post it.'),
                default => __('This expense is above the approval limit: someone else with approval rights must post it.'),
            }, 'post');
        }
    }

    /**
     * Post now, or — above the limit without the right approver — keep the
     * draft and tell the approvers. Returns the (possibly still draft) entry.
     */
    public function postOrHold(Ledger $ledger, JournalEntry $entry, ?User $user): JournalEntry
    {
        if ($this->needsApproval($entry) && ! $this->canApprove($entry, $user)) {
            $this->requestApproval($entry, $user);

            return $entry;
        }

        return $ledger->post($entry, $user);
    }

    /** Tell the approvers (after commit). */
    public function requestApproval(JournalEntry $entry, ?User $requester): void
    {
        $approvers = User::query()->humans()->where('is_active', true)
            ->whereNotIn('id', array_filter([$requester?->id, $entry->created_by, $entry->last_edited_by]))
            ->get()
            ->filter(fn (User $u) => $u->can(Permission::FinanceApprove->value, $entry->entity_id));

        // Saved already: a mail outage (reported) must not look like a failure, nor stop what else runs after commit.
        DB::afterCommit(fn () => rescue(fn () => Notification::send($approvers, new ExpenseAwaitingApproval($entry, $requester !== null ? $requester->name : __('Automation')))));
    }
}
