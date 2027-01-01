<?php

namespace App\Banking;

use App\Commitments\InboxPayment;
use App\Commitments\PaymentMatcher;
use App\Enums\JournalType;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordTransfer;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Bank statement lines → books (PRD §5.4 CSV import). Duplicates (same
 * account, date, amount and reference) are kept but marked, so the same
 * statement can be imported twice safely.
 */
final class BankInbox
{
    /** How far a matched entry's date may be from the statement line. */
    public const MATCH_WINDOW_DAYS = 7;

    public function __construct(
        private readonly CsvStatement $csv,
        private readonly RecordCashflow $cashflow,
        private readonly RecordTransfer $transfer,
        private readonly Ledger $ledger,
    ) {}

    /** @param array<string, mixed> $mapping */
    public function import(MoneyAccount $account, string $contents, string $fileName, array $mapping, User $user): BankImport
    {
        $lines = $this->csv->parse($contents, $mapping, $account->currency_code);
        if ($lines === []) {
            throw new LedgerException(__('No statement lines found with this mapping.'), 'mapping');
        }

        return $this->importLines($account, $lines, $fileName, $mapping, $user);
    }

    /**
     * Store already-parsed statement lines (CSV upload, or lines an assistant
     * read from a PDF/XLSX statement).
     *
     * @param  list<array{date: string, amount: string, description: string|null, reference: string|null, counterparty: string|null}>  $lines
     * @param  array<string, mixed>  $mapping
     */
    public function importLines(MoneyAccount $account, array $lines, string $fileName, array $mapping, User $user): BankImport
    {
        return DB::transaction(function () use ($account, $lines, $fileName, $mapping, $user) {
            // Serialise imports of one account so duplicate checks are reliable.
            MoneyAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            $import = BankImport::query()->create(['money_account_id' => $account->id, 'file_name' => mb_substr($fileName, 0, 255), 'mapping' => $mapping, 'created_by' => $user->id]);
            $duplicates = 0;
            // Count-based: a line is a duplicate only while earlier imports still
            // hold an unmatched copy of it. Two coffees known, three in the new
            // file → two duplicates, the third stays pending.
            // Rows flagged as duplicates at their own import never count as known
            // copies, whatever happened to them later (ignored, reopened).
            $key = fn (string $date, mixed $amount, ?string $reference) => $date."\0".Money::str(BigDecimal::of((string) $amount))."\0".($reference ?? "\1");
            $dates = array_column($lines, 'date');
            $known = [];
            if ($dates !== []) {
                BankImportRow::query()->where('money_account_id', $account->id)->where('bank_import_id', '!=', $import->id)
                    ->where('flagged_duplicate', false)
                    ->whereDate('date', '>=', min($dates))->whereDate('date', '<=', max($dates))
                    ->get(['date', 'amount', 'reference'])
                    ->each(function (BankImportRow $r) use (&$known, $key) {
                        $k = $key($r->date->toDateString(), $r->amount, $r->reference);
                        $known[$k] = ($known[$k] ?? 0) + 1;
                    });
            }
            $used = [];

            foreach ($lines as $l) {
                $k = $key($l['date'], $l['amount'], $l['reference'] ?? null);
                $used[$k] = ($used[$k] ?? 0) + 1;
                $duplicate = $used[$k] <= ($known[$k] ?? 0);
                $duplicates += $duplicate ? 1 : 0;

                $import->rows()->create([
                    'money_account_id' => $account->id,
                    'date' => $l['date'],
                    'amount' => $l['amount'],
                    'description' => $l['description'],
                    'reference' => $l['reference'],
                    'counterparty_name' => $l['counterparty'],
                    'status' => $duplicate ? 'duplicate' : 'pending',
                    'flagged_duplicate' => $duplicate,
                ]);
            }

            $import->update(['rows_count' => count($lines), 'duplicates_count' => $duplicates]);
            activity('finance')->causedBy($user)->performedOn($import)->withProperties(['rows' => count($lines), 'duplicates' => $duplicates])->event('bank_imported')->log('bank_imported');
            // In this order: a line that pays an invoice or a recorded payment is not for a rule.
            PaymentMatcher::runAfterCommit([$account->id]);
            BankRules::runAfterCommit($import, $user);

            return $import;
        });
    }

    /**
     * Book as an expense (money out) or income (money in), or as a transfer
     * to/from another money account of the same entity.
     *
     * @param  array<string, mixed>  $input  kind? (cashflow|transfer), category_id or splits (category_id + amount each), counterparty_id?, description?, rate?,
     *                                       other_account_id?, amount_other?, rate_other?, confirm_duplicate?, bank_rule_id? (the rule booking it)
     */
    public function book(BankImportRow $row, array $input, User $user, bool $post): JournalEntry
    {
        return DB::transaction(function () use ($row, $input, $user, $post) {
            $row = $this->lockPending($row);
            if ($row->status === 'duplicate' && ! filter_var($input['confirm_duplicate'] ?? false, FILTER_VALIDATE_BOOL)) {
                throw new LedgerException(__('This line looks like a duplicate of an earlier import. Confirm to book it anyway.'), 'confirm_duplicate');
            }
            $account = $row->moneyAccount;
            $amount = BigDecimal::of($row->amount);
            $description = filled($input['description'] ?? null) ? (string) $input['description'] : ($row->description ?? $row->reference ?? 'Bank statement line');

            if (($input['kind'] ?? 'cashflow') === 'transfer') {
                $out = $amount->isNegative();
                $other = (int) ($input['other_account_id'] ?? 0);
                if ($other === 0) {
                    throw new LedgerException(__('Choose the other account.'), 'other_account_id');
                }
                $otherAmount = $input['amount_other'] ?? null;
                if (blank($otherAmount) && MoneyAccount::query()->whereKey($other)->value('currency_code') === $account->currency_code) {
                    $otherAmount = Money::str($amount->abs());
                }
                // Speak the inbox dialog's field names.
                $fields = $out
                    ? ['to_account_id' => 'other_account_id', 'amount_to' => 'amount_other', 'rate_to' => 'rate_other', 'rate_from' => 'rate', 'amount_from' => 'row']
                    : ['from_account_id' => 'other_account_id', 'amount_from' => 'amount_other', 'rate_from' => 'rate_other', 'rate_to' => 'rate', 'amount_to' => 'row'];
                try {
                    $entry = $this->transfer->handle([
                        'entity_id' => $account->entity_id,
                        'date' => $row->date->toDateString(),
                        'from_account_id' => $out ? $account->id : $other,
                        'to_account_id' => $out ? $other : $account->id,
                        'amount_from' => $out ? Money::str($amount->abs()) : $otherAmount,
                        'amount_to' => $out ? $otherAmount : Money::str($amount->abs()),
                        'rate_from' => $out ? ($input['rate'] ?? null) : ($input['rate_other'] ?? null),
                        'rate_to' => $out ? ($input['rate_other'] ?? null) : ($input['rate'] ?? null),
                        'description' => $description,
                        'source' => 'bank_import',
                    ], $user, $post);
                } catch (LedgerException $e) {
                    throw new LedgerException($e->getMessage(), $fields[$e->field] ?? $e->field);
                }
            } else {
                $entry = $this->cashflow->handle($amount->isNegative() ? JournalType::Expense : JournalType::Income, [
                    'entity_id' => $account->entity_id,
                    'date' => $row->date->toDateString(),
                    'money_account_id' => $account->id,
                    'category_id' => $input['category_id'] ?? null,
                    'splits' => $input['splits'] ?? null,
                    'amount' => (string) $amount->abs()->strippedOfTrailingZeros(),
                    'rate' => $input['rate'] ?? null,
                    'counterparty_id' => $input['counterparty_id'] ?? null,
                    'description' => $description,
                    'source' => 'bank_import',
                ], $user, $post);
            }
            $this->resolve($row, 'booked', $entry, true, $user, isset($input['bank_rule_id']) ? (int) $input['bank_rule_id'] : null);

            return $entry;
        });
    }

    /**
     * Book several lines as expenses or income, each on its own: one that
     * can't be booked (closed month, no rate, possible duplicate) stays in the
     * inbox and says why, the others go on.
     *
     * @param  array<int, array{category_id: int, counterparty_id: int|null, bank_rule_id?: int}>  $choices  by line id
     * @return array{booked: int, failed: array<int, string>} failed: line id => reason
     */
    public function bookMany(array $choices, User $user, bool $post): array
    {
        // One order for everyone, so two people booking the same lines don't block each other.
        ksort($choices);
        $rows = BankImportRow::query()->whereKey(array_keys($choices))->get()->keyBy('id');
        $booked = 0;
        $failed = [];
        foreach ($choices as $id => $choice) {
            $row = $rows->get($id);
            if ($row === null) {
                continue;
            }
            try {
                // Asked line by line: booking the one before may have shown what this one pays.
                $payment = InboxPayment::forLines('bank_import_row_id', [$id])[$id] ?? null;
                if ($payment !== null && ($payment['invoice'] !== null || $payment['entryId'] !== null)) {
                    throw new LedgerException(__('What it pays is in the books already: booking it as new would count it twice.'), 'row');
                }
                $this->book($row, $choice, $user, $post);
                $booked++;
            } catch (LedgerException $e) {
                $failed[$id] = $e->getMessage();
            } catch (Throwable $e) {
                // It may have been raised after the line was saved.
                report($e);
                if ($row->fresh()?->status === 'booked') {
                    $booked++;
                } else {
                    $failed[$id] = __('Something went wrong with this line. Try it again on its own.');
                }
            }
        }

        return ['booked' => $booked, 'failed' => $failed];
    }

    /** Match a line to an entry already in the books. */
    public function link(BankImportRow $row, int $entryId, User $user): void
    {
        DB::transaction(function () use ($row, $entryId, $user) {
            $row = $this->lockPending($row);
            $account = $row->moneyAccount;
            $entry = JournalEntry::query()->whereKey($entryId)->where('entity_id', $account->entity_id)->lockForUpdate()->first();
            if ($entry === null || ! $entry->isPosted() || $entry->reversal_of_id !== null || $entry->reversedBy()->exists()) {
                throw new LedgerException(__('Choose a posted, not reversed entry of this account.'), 'journal_entry_id');
            }
            $lines = $entry->lines()->where('gl_account_id', $account->gl_account_id)->get();
            if ($lines->isEmpty()) {
                throw new LedgerException(__('That entry does not touch this account.'), 'journal_entry_id');
            }
            // Same direction and amount in the account currency (debit = money in).
            $net = $lines->reduce(fn (BigDecimal $c, JournalLine $l) => BigDecimal::of($l->debit)->isPositive() ? $c->plus(BigDecimal::of($l->amount)) : $c->minus(BigDecimal::of($l->amount)), BigDecimal::zero());
            if (! $net->isEqualTo(BigDecimal::of($row->amount))) {
                throw new LedgerException(__('That entry moves :entry :currency through this account; the statement line is :amount :currency.', [
                    'entry' => Money::str($net),
                    'amount' => Money::str(BigDecimal::of($row->amount)),
                    'currency' => $account->currency_code,
                ]), 'journal_entry_id');
            }
            if (abs($entry->date->diffInDays($row->date, false)) > self::MATCH_WINDOW_DAYS) {
                throw new LedgerException(__('That entry is dated :date, more than :n days from the statement line.', ['date' => $entry->date->toDateString(), 'n' => self::MATCH_WINDOW_DAYS]), 'journal_entry_id');
            }
            if (BankImportRow::query()->where('journal_entry_id', $entry->id)->where('money_account_id', $account->id)->where('status', 'booked')->exists()) {
                throw new LedgerException(__('Another statement line is already matched to this entry.'), 'journal_entry_id');
            }
            $this->resolve($row, 'booked', $entry, false, $user);
        });
    }

    public function ignore(BankImportRow $row, User $user): void
    {
        DB::transaction(function () use ($row, $user) {
            $row = BankImportRow::query()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, ['pending', 'duplicate'], true)) {
                throw new LedgerException(__('This line is already booked. Reopen it first.'), 'row');
            }
            $this->resolve($row, 'ignored', null, false, $user);
        });
    }

    /** Back to the inbox; a draft it created is deleted, a posted one must be reversed first. */
    public function reopen(BankImportRow $row, User $user): void
    {
        DB::transaction(function () use ($row, $user) {
            /** @var BankImportRow $row */
            $row = BankImportRow::query()->with('journalEntry')->whereKey($row->id)->lockForUpdate()->firstOrFail();
            $entry = $row->journalEntry;
            if ($row->created_entry && $entry !== null) {
                if ($entry->isPosted() && ! $entry->reversedBy()->exists()) {
                    throw new LedgerException(__('The entry is posted. Reverse it first, then reopen the line.'), 'row');
                }
                if (! $entry->isPosted()) {
                    $files = $entry->attachments()->get(['disk', 'path'])->all();
                    $this->ledger->deleteDraft($entry, $user);
                    // Attached receipts go with the draft, once the delete is committed.
                    DB::afterCommit(function () use ($files) {
                        foreach ($files as $file) {
                            Storage::disk($file->disk)->delete($file->path);
                        }
                    });
                }
            }
            $row->forceFill(['status' => $row->flagged_duplicate ? 'duplicate' : 'pending', 'journal_entry_id' => null, 'created_entry' => false, 'bank_rule_id' => null, 'resolved_by' => null, 'resolved_at' => null])->save();
        });
    }

    private function lockPending(BankImportRow $row): BankImportRow
    {
        /** @var BankImportRow $locked */
        $locked = BankImportRow::query()->with('moneyAccount')->whereKey($row->id)->lockForUpdate()->firstOrFail();
        if (! in_array($locked->status, ['pending', 'duplicate'], true)) {
            throw new LedgerException(__('This line is already resolved. Reopen it first.'), 'row');
        }

        return $locked;
    }

    private function resolve(BankImportRow $row, string $status, ?JournalEntry $entry, bool $created, User $user, ?int $ruleId = null): void
    {
        $row->forceFill([
            'status' => $status,
            'journal_entry_id' => $entry?->id,
            'created_entry' => $created,
            'bank_rule_id' => $ruleId,
            'resolved_by' => $user->id,
            'resolved_at' => now(),
        ])->save();
        if ($status === 'booked') {
            // The entry names the counterparty: a payment may be recognised now.
            PaymentMatcher::runAfterCommit([$row->money_account_id]);
        }
    }
}
