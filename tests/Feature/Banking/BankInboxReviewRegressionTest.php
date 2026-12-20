<?php

namespace Tests\Feature\Banking;

use App\Models\BankImportRow;
use App\Models\MoneyAccount;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

/** Regression tests from the review of the bank-inbox fixes. */
class BankInboxReviewRegressionTest extends LedgerTestCase
{
    private const MAP = ['delimiter' => ',', 'has_header' => true, 'date' => 0, 'date_format' => 'Y-m-d', 'amount' => 1, 'description' => 2, 'reference' => 3, 'decimal' => '.'];

    private function upload(MoneyAccount $account, string $csv): TestResponse
    {
        return $this->post(route('finance.bank-inbox.store'), [
            'money_account_id' => $account->id,
            'file' => UploadedFile::fake()->createWithContent('s.csv', $csv),
            'mapping' => self::MAP,
        ]);
    }

    public function test_a_transfer_booked_from_the_inbox_is_changed_only_from_the_inbox(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e, name: 'A');
        $savings = $this->moneyAccount($e, name: 'B');
        $this->actingAs($this->owner());
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-06,200.00,From savings,T2\n")->assertSessionHasNoErrors();
        $row = BankImportRow::query()->firstOrFail();
        $this->post(route('finance.bank-inbox.book', $row), ['kind' => 'transfer', 'other_account_id' => $savings->id])->assertSessionHasNoErrors();
        $entry = $row->fresh()->journalEntry;

        $this->assertSame('bank_import', $entry->meta['source'] ?? null);
        $this->delete(route('finance.transactions.destroy', $entry));
        $this->assertNotNull($entry->fresh());
        $this->assertSame('booked', $row->fresh()->status);
    }

    public function test_a_flagged_duplicate_never_counts_as_a_known_copy(): void
    {
        $bank = $this->moneyAccount($this->entity());
        $this->actingAs($this->owner());
        $coffee = "2026-11-05,-3.50,Coffee,\n";
        $this->upload($bank, "Date,Amount,Text,Ref\n{$coffee}")->assertSessionHasNoErrors();
        $this->upload($bank, "Date,Amount,Text,Ref\n{$coffee}")->assertSessionHasNoErrors();
        $duplicate = BankImportRow::query()->where('status', 'duplicate')->sole();
        $this->post(route('finance.bank-inbox.ignore', $duplicate))->assertSessionHasNoErrors();

        // The same coffee again plus a genuine second coffee that day.
        $this->upload($bank, "Date,Amount,Text,Ref\n{$coffee}{$coffee}")->assertSessionHasNoErrors();
        $this->assertSame(['pending', 'duplicate'], BankImportRow::query()->orderByDesc('id')->limit(2)->pluck('status')->all());

        // Reopening an ignored duplicate brings back its duplicate flag.
        $this->post(route('finance.bank-inbox.reopen', $duplicate))->assertSessionHasNoErrors();
        $this->assertSame('duplicate', $duplicate->fresh()->status);
    }

    public function test_an_oversized_csv_amount_is_a_mapping_error(): void
    {
        $bank = $this->moneyAccount($this->entity());
        $this->actingAs($this->owner());

        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-05,123456789012345678901.00,Big,\n")->assertSessionHasErrors('mapping');
        $this->assertSame(0, BankImportRow::query()->count());
    }

    public function test_reversing_a_booked_lines_entry_sends_the_line_back_to_the_inbox(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        $this->actingAs($this->owner());
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-05,-40.00,Taxi,R1\n")->assertSessionHasNoErrors();
        $row = BankImportRow::query()->firstOrFail();
        $this->post(route('finance.bank-inbox.book', $row), ['category_id' => $this->account($e, '6100')->id, 'post' => true])->assertSessionHasNoErrors();
        $entry = $row->fresh()->journalEntry;

        $this->post(route('finance.transactions.reverse', $entry), ['reason' => 'Forgot the description'])->assertSessionHasNoErrors();

        $this->assertSame('pending', $row->fresh()->status);
        $this->assertNull($row->fresh()->journal_entry_id);
        $this->assertTrue($entry->fresh()->isPosted());
    }

    public function test_reopening_a_line_deletes_its_drafts_attached_files(): void
    {
        $disk = (string) config('filesystems.documents');
        Storage::fake($disk);
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        $this->actingAs($this->owner());
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-05,-40.00,Taxi,R1\n")->assertSessionHasNoErrors();
        $row = BankImportRow::query()->firstOrFail();
        $this->post(route('finance.bank-inbox.book', $row), ['category_id' => $this->account($e, '6100')->id])->assertSessionHasNoErrors();
        $entry = $row->fresh()->journalEntry;
        $this->post(route('finance.transactions.attachments.store', $entry), ['files' => [UploadedFile::fake()->create('r.pdf', 10, 'application/pdf')]])->assertSessionHasNoErrors();
        $path = $entry->attachments()->sole()->path;
        Storage::disk($disk)->assertExists($path);

        $this->post(route('finance.bank-inbox.reopen', $row))->assertSessionHasNoErrors();

        $this->assertNull($entry->fresh());
        Storage::disk($disk)->assertMissing($path);
    }
}
