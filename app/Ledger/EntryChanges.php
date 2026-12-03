<?php

namespace App\Ledger;

use App\Enums\JournalType;
use App\Enums\Permission;
use App\Models\JournalEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Posting, reversing and deleting an entry as a user does it (transaction
 * page, assistant): an intercompany pair always moves as a whole, the user
 * needs finance.post in every entity of it (plus finance.journal_manual for
 * manual journals), and payroll entries are changed from their run only.
 * Period locks and the approval rule are enforced by the Ledger.
 */
final class EntryChanges
{
    public function __construct(private readonly Ledger $ledger) {}

    /**
     * The entry and, for intercompany operations, its sibling.
     *
     * @return Collection<int, JournalEntry>
     */
    public function group(JournalEntry $entry): Collection
    {
        return $entry->group_uuid === null
            ? collect([$entry])
            : JournalEntry::query()->where('group_uuid', $entry->group_uuid)->orderBy('id')->get();
    }

    /** @param Collection<int, JournalEntry> $group */
    public function authorize(User $user, Collection $group): void
    {
        foreach ($group as $e) {
            Gate::forUser($user)->authorize(Permission::FinancePost->value, $e->entity_id);
            if ($e->type === JournalType::Manual) {
                Gate::forUser($user)->authorize(Permission::FinanceJournalManual->value, $e->entity_id);
            }
            // Payroll entries follow their run (reopen / reverse payment there).
            if (($e->meta['source'] ?? null) === 'payroll') {
                throw ValidationException::withMessages(['entry' => __('Payroll entries are changed from the payroll run.')]);
            }
            // Invoice entries follow their document (cancel it, or its payment).
            if (($e->meta['source'] ?? null) === 'invoice') {
                throw ValidationException::withMessages(['entry' => __('Invoice entries are changed from the invoice.')]);
            }
        }
    }

    /**
     * Post the entry (and its intercompany sibling).
     *
     * @return list<JournalEntry>
     */
    public function post(JournalEntry $entry, User $user): array
    {
        $group = $this->group($entry);
        $this->authorize($user, $group);

        // postGroup locks both entries and entities in id order (no deadlocks
        // between opposite intercompany transfers).
        return $this->ledger->postGroup(array_values($group->all()), $user);
    }

    /** Reverse the entry (and its sibling); returns the reversal of $entry. */
    public function reverse(JournalEntry $entry, ?CarbonImmutable $date, User $user, ?string $reason = null): JournalEntry
    {
        $group = $this->group($entry);
        $this->authorize($user, $group);

        return DB::transaction(function () use ($group, $entry, $date, $user, $reason) {
            $result = null;
            $uuid = $group->count() > 1 ? (string) Str::uuid() : null;
            foreach ($group as $e) {
                $r = $this->ledger->reverse($e, $date, $user, $reason, $uuid);
                if ($e->is($entry)) {
                    $result = $r;
                }
            }

            /** @var JournalEntry $result */
            return $result;
        });
    }

    /**
     * Delete a draft (and its sibling) with its attachment files. Drafts from
     * the bank inbox are reopened there instead.
     *
     * @return list<int> ids of the deleted entries
     */
    public function delete(JournalEntry $entry, User $user): array
    {
        $group = $this->group($entry);
        $this->authorize($user, $group);
        if (($entry->meta['source'] ?? null) === 'bank_import') {
            throw ValidationException::withMessages(['entry' => __('This entry comes from the bank inbox. Reopen the line there instead.')]);
        }

        $paths = $group->flatMap(fn (JournalEntry $e) => $e->attachments()->get(['disk', 'path']))->all();

        DB::transaction(fn () => $group->each(fn (JournalEntry $e) => $this->ledger->deleteDraft($e, $user)));

        // Files go once the rows are gone (an outer transaction may still roll back).
        DB::afterCommit(function () use ($paths) {
            foreach ($paths as $file) {
                Storage::disk($file->disk)->delete($file->path);
            }
        });

        return array_values($group->map(fn (JournalEntry $e) => $e->id)->all());
    }
}
