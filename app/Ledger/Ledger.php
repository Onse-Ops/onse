<?php

namespace App\Ledger;

use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Models\AccountingPeriod;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\JournalEntryDescriptionChange;
use App\Models\JournalLine;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only way journal entries are written.
 *
 * Invariants (also enforced by Postgres triggers, see the ledger migration):
 * - every line is one-sided, positive, on a postable active account of the
 *   entry's entity, in the account's currency when it is restricted;
 * - a posted entry balances exactly in functional currency, has a number and
 *   is never changed or deleted again — corrections are reversals; only its
 *   description may be corrected, with history (changeDescription);
 * - nothing posts into a locked month.
 */
final class Ledger
{
    /**
     * @param  list<LineInput>  $lines
     * @param  array<string, mixed>|null  $meta
     */
    public function createDraft(Entity $entity, CarbonImmutable $date, string $description, JournalType $type, array $lines, ?User $user, ?array $meta = null, ?string $groupUuid = null): JournalEntry
    {
        return DB::transaction(function () use ($entity, $date, $description, $type, $lines, $user, $meta, $groupUuid) {
            $entry = JournalEntry::query()->create([
                'entity_id' => $entity->id,
                'date' => $date->toDateString(),
                'description' => $description,
                'type' => $type,
                'status' => JournalStatus::Draft,
                'meta' => $meta,
                'group_uuid' => $groupUuid,
                'created_by' => $user?->id,
            ]);

            $this->writeLines($entry, $entity, $lines);

            activity('finance')->causedBy($user)->performedOn($entry)->event('draft_created')
                ->withProperties(['type' => $type->value])->log('draft_created');

            return $entry;
        });
    }

    /**
     * Replace a draft's content.
     *
     * @param  list<LineInput>  $lines
     * @param  array<string, mixed>|null  $meta
     */
    public function updateDraft(JournalEntry $entry, CarbonImmutable $date, string $description, array $lines, ?User $user, ?array $meta = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $date, $description, $lines, $user, $meta) {
            $entry = $this->lockDraft($entry);

            $entry->update(['date' => $date->toDateString(), 'description' => $description, 'meta' => $meta]);
            $entry->forceFill(['last_edited_by' => $user?->id])->save();
            $entry->lines()->delete();
            $this->writeLines($entry, $entry->entity, $lines);

            activity('finance')->causedBy($user)->performedOn($entry)->event('draft_updated')->log('draft_updated');

            return $entry->refresh();
        });
    }

    /**
     * Correct a posted entry's description, the one thing of it that may
     * change: the former text is kept in its history (Postgres refuses the
     * change without that row) and audited. Lines that carried the old text
     * take the new one; lines with their own description keep it. Not in a
     * locked month. Drafts are edited with updateDraft.
     */
    public function changeDescription(JournalEntry $entry, string $description, ?User $user): JournalEntry
    {
        $description = trim($description);
        if ($description === '') {
            throw new LedgerException(__('Enter a description.'), 'description');
        }
        if (mb_strlen($description) > 500) {
            throw new LedgerException(__('The description may not be longer than :max characters.', ['max' => 500]), 'description');
        }

        return DB::transaction(function () use ($entry, $description, $user) {
            /** @var JournalEntry $entry */
            $entry = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if (! $entry->isPosted()) {
                throw new LedgerException(__('Edit the draft to change its description.'), 'description');
            }
            // A closed month stays as it was sent out; reopen it first. The
            // entity row lock serialises with month close, as in post().
            $entity = Entity::query()->whereKey($entry->entity_id)->lock(Entity::BOOKS_LOCK)->firstOrFail();
            if ($this->isPeriodLocked($entity, $entry->date)) {
                throw $this->closed($entity, $entry->date, __(':month is closed for :entity. Reopen it to change the description.', ['month' => $entry->date->format('Y-m'), 'entity' => $entity->code]), 'description');
            }
            $old = $entry->description;
            if ($old === $description) {
                return $entry;
            }

            JournalEntryDescriptionChange::query()->create([
                'journal_entry_id' => $entry->id,
                'old_description' => $old,
                'new_description' => $description,
                'changed_by' => $user?->id,
            ]);
            $entry->forceFill(['description' => $description])->save();
            $entry->lines()->where('description', $old)->update(['description' => $description]);

            activity('finance')->causedBy($user)->performedOn($entry)->event('journal_description_changed')
                ->withProperties(['old' => $old, 'new' => $description])->log('journal_description_changed');

            return $entry;
        });
    }

    public function deleteDraft(JournalEntry $entry, ?User $user): void
    {
        DB::transaction(function () use ($entry, $user) {
            $entry = $this->lockDraft($entry);

            activity('finance')->causedBy($user)->performedOn($entry)->event('draft_deleted')
                ->withProperties(['description' => $entry->description, 'date' => $entry->date->toDateString()])
                ->log('draft_deleted');

            $entry->attachments()->get()->each->delete();
            $entry->delete();
        });
    }

    public function post(JournalEntry $entry, ?User $user): JournalEntry
    {
        return DB::transaction(function () use ($entry, $user) {
            $entry = $this->lockDraft($entry);
            // Serialises with month close (PeriodController locks the same row).
            $entity = Entity::query()->whereKey($entry->entity_id)->lock(Entity::BOOKS_LOCK)->firstOrFail();

            $this->assertPeriodOpen($entity, $entry->date);
            $this->assertBalanced($entry);
            if ($entry->type === JournalType::Value) {
                Things::assertStillTrue($entry);
            }
            app(Approvals::class)->assertCanPost($entry, $user);
            // Accounts may have been deactivated or archived since the draft.
            foreach ($entry->lines()->with('account.moneyAccount')->get() as $line) {
                $this->assertUsable($line->account, $entity, $line->currency_code);
                if ($line->account->moneyAccount?->archived_at !== null) {
                    throw new LedgerException(__('Account :code belongs to an archived money account.', ['code' => $line->account->code]), 'lines');
                }
            }

            $entry->forceFill([
                'status' => JournalStatus::Posted,
                'number' => $this->nextNumber($entity, $entry->date),
                'posted_by' => $user?->id,
                'posted_at' => now(),
            ])->save();

            activity('finance')->causedBy($user)->performedOn($entry)->event('journal_posted')
                ->withProperties(['number' => $entry->number])->log('journal_posted');

            return $entry;
        });
    }

    /**
     * Post entries that belong together (an intercompany pair) in one
     * transaction. The entries and then their entity rows are locked up front
     * in id order (the same entry-then-entity order post() uses), so two
     * opposite transfers posted at once cannot deadlock. Returns the posted
     * entries in the given order.
     *
     * @param  list<JournalEntry>  $entries
     * @return list<JournalEntry>
     */
    public function postGroup(array $entries, ?User $user): array
    {
        return DB::transaction(function () use ($entries, $user) {
            JournalEntry::query()->whereKey(collect($entries)->pluck('id')->all())->orderBy('id')->lockForUpdate()->get(['id']);
            Entity::query()->whereKey(collect($entries)->pluck('entity_id')->unique()->all())->orderBy('id')->lock(Entity::BOOKS_LOCK)->get(['id']);

            return array_map(fn (JournalEntry $e) => $this->post($e, $user), $entries);
        });
    }

    /**
     * Post an exact mirror image of a posted entry, dated $date (default
     * today; a value update always on its own day). The original stays
     * untouched; the pair nets to zero.
     */
    public function reverse(JournalEntry $entry, ?CarbonImmutable $date, ?User $user, ?string $reason = null, ?string $groupUuid = null): JournalEntry
    {
        return DB::transaction(function () use ($entry, $date, $user, $reason, $groupUuid) {
            /** @var JournalEntry $entry */
            $entry = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if (! $entry->isPosted()) {
                throw new LedgerException(__('Only posted entries can be reversed. Delete the draft instead.'));
            }
            if ($entry->type === JournalType::Reversal) {
                throw new LedgerException(__('A reversal cannot be reversed. Record a new entry instead.'));
            }
            if ($entry->reversedBy()->exists()) {
                throw new LedgerException(__('This entry has already been reversed.'));
            }

            if ($entry->type === JournalType::Value) {
                $date = Things::reversalDate($entry, $date);
                if ($this->isPeriodLocked($entry->entity, $date)) {
                    throw new LedgerException(__('The month of this update is closed, so it stays. Enter the right value on a later day instead.'), 'date');
                }
            }
            $date ??= CarbonImmutable::today();
            if ($date->lt($entry->date)) {
                throw new LedgerException(__('A reversal cannot be dated before the entry it reverses.'), 'date');
            }

            $reversal = JournalEntry::query()->create([
                'entity_id' => $entry->entity_id,
                'date' => $date->toDateString(),
                'description' => __('Reversal of :number', ['number' => $entry->number], 'en').($reason ? ' — '.$reason : ''),
                'type' => JournalType::Reversal,
                'status' => JournalStatus::Draft,
                'reversal_of_id' => $entry->id,
                // Why, on its own: the Reversals page shows it.
                'meta' => $reason !== null && trim($reason) !== '' ? ['reason' => trim($reason)] : null,
                // Reversals of an intercompany pair stay paired.
                'group_uuid' => $groupUuid,
                'created_by' => $user?->id,
            ]);

            foreach ($entry->lines as $line) {
                JournalLine::query()->create([
                    'journal_entry_id' => $reversal->id,
                    'line_no' => $line->line_no,
                    'gl_account_id' => $line->gl_account_id,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'currency_code' => $line->currency_code,
                    'amount' => $line->amount,
                    'rate' => $line->rate,
                    'counterparty_id' => $line->counterparty_id,
                    'person_id' => $line->person_id,
                    'description' => $line->description,
                ]);
            }

            $posted = $this->post($reversal, $user);

            activity('finance')->causedBy($user)->performedOn($entry)->event('journal_reversed')
                ->withProperties(['reversal' => $posted->number, 'reason' => $reason])->log('journal_reversed');

            return $posted;
        });
    }

    public function isPeriodLocked(Entity $entity, CarbonImmutable $date): bool
    {
        return AccountingPeriod::query()
            ->where('entity_id', $entity->id)
            ->whereDate('month', $date->startOfMonth()->toDateString())
            ->whereNotNull('locked_at')
            ->exists();
    }

    public function assertPeriodOpen(Entity $entity, CarbonImmutable $date): void
    {
        if ($this->isPeriodLocked($entity, $date)) {
            throw $this->closed($entity, $date, __(':month is closed for :entity. Reopen it or use a date in an open month.', ['month' => $date->format('Y-m'), 'entity' => $entity->code]), 'date');
        }
    }

    /** Without the accounting module there is no screen to reopen a month: say what comes first. */
    private function closed(Entity $entity, CarbonImmutable $date, string $message, string $field): LedgerException
    {
        return new LedgerException(Modules::on(Module::Accounting) ? $message : __(':month is closed for :entity. To reopen it, an owner first turns on “:module” in Settings → Modules.', [
            'month' => $date->format('Y-m'), 'entity' => $entity->code, 'module' => Module::Accounting->label(),
        ]), $field);
    }

    /**
     * @param  list<LineInput>  $lines
     */
    private function writeLines(JournalEntry $entry, Entity $entity, array $lines): void
    {
        if (count($lines) < 2) {
            throw new LedgerException(__('An entry needs at least two lines.'), 'lines');
        }

        foreach ($lines as $i => $line) {
            $this->assertUsable($line->account, $entity, $line->currency);

            if (! $line->amount->isPositive() || ! $line->rate->isPositive()) {
                throw new LedgerException(__('Amounts and rates must be greater than zero.'), 'lines');
            }

            $functional = $line->functional ?? Money::convert($line->amount, $line->rate, $entity->functional_currency);

            if (! $functional->isPositive()) {
                throw new LedgerException(__('Line :n is too small to record in :currency.', ['n' => $i + 1, 'currency' => $entity->functional_currency]), 'lines');
            }
            // numeric(38,18) holds 20 integer digits: refuse rather than fail in SQL.
            if (Money::overflows($line->amount) || Money::overflows($line->rate) || Money::overflows($functional)) {
                throw new LedgerException(__('The amount is too large.'), 'lines');
            }

            JournalLine::query()->create([
                'journal_entry_id' => $entry->id,
                'line_no' => $i + 1,
                'gl_account_id' => $line->account->id,
                'debit' => Money::str($line->debit ? $functional : BigDecimal::zero()),
                'credit' => Money::str($line->debit ? BigDecimal::zero() : $functional),
                'currency_code' => $line->currency,
                'amount' => Money::str($line->amount),
                'rate' => Money::str($line->rate),
                'counterparty_id' => $line->counterpartyId,
                'person_id' => $line->personId,
                'description' => $line->description,
            ]);
        }
    }

    private function assertUsable(GlAccount $account, Entity $entity, string $currency): void
    {
        if ($account->entity_id !== $entity->id) {
            throw new LedgerException(__('Account :code belongs to another entity.', ['code' => $account->code]), 'lines');
        }
        if (! $account->is_postable || ! $account->is_active) {
            throw new LedgerException(__('Account :code cannot be posted to.', ['code' => $account->code]), 'lines');
        }
        if ($account->currency_code !== null && $account->currency_code !== $currency) {
            throw new LedgerException(__('Account :code only accepts :currency.', ['code' => $account->code, 'currency' => $account->currency_code]), 'lines');
        }
    }

    private function assertBalanced(JournalEntry $entry): void
    {
        $lines = $entry->lines()->get();

        if ($lines->count() < 2) {
            throw new LedgerException(__('An entry needs at least two lines.'), 'lines');
        }

        $debit = $lines->reduce(fn (BigDecimal $sum, JournalLine $l) => $sum->plus($l->debit), BigDecimal::zero());
        $credit = $lines->reduce(fn (BigDecimal $sum, JournalLine $l) => $sum->plus($l->credit), BigDecimal::zero());

        if (! $debit->isEqualTo($credit)) {
            throw new LedgerException(__('Debits (:debit) and credits (:credit) do not balance.', [
                'debit' => (string) $debit->strippedOfTrailingZeros(),
                'credit' => (string) $credit->strippedOfTrailingZeros(),
            ]), 'lines');
        }
    }

    /** Lock and return a draft, refusing anything already posted. */
    private function lockDraft(JournalEntry $entry): JournalEntry
    {
        /** @var JournalEntry $locked */
        $locked = JournalEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

        if ($locked->isPosted()) {
            throw new LedgerException(__('Posted entries cannot be changed. Reverse the entry instead.'));
        }

        return $locked;
    }

    private function nextNumber(Entity $entity, CarbonImmutable $date): string
    {
        $year = (int) $date->format('Y');

        DB::table('journal_sequences')->insertOrIgnore(['entity_id' => $entity->id, 'year' => $year, 'last_number' => 0]);
        $row = DB::table('journal_sequences')->where('entity_id', $entity->id)->where('year', $year)->lockForUpdate()->first();
        $next = (int) $row->last_number + 1;
        DB::table('journal_sequences')->where('entity_id', $entity->id)->where('year', $year)->update(['last_number' => $next]);

        return sprintf('%s-%d-%06d', $entity->code, $year, $next);
    }
}
