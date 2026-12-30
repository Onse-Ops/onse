<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\BankImportRow;
use App\Models\Commitment;
use App\Models\JournalEntry;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

class BankImportAndCommitmentDraftsTest extends LedgerTestCase
{
    private function upload(int $accountId, string $csv, array $mapping = []): TestResponse
    {
        return $this->post(route('finance.bank-inbox.store'), [
            'money_account_id' => $accountId,
            'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
            'mapping' => array_merge(['delimiter' => ';', 'has_header' => true, 'date' => 0, 'date_format' => 'd.m.Y', 'amount' => 1, 'description' => 2, 'reference' => 3, 'decimal' => ','], $mapping),
        ]);
    }

    public function test_import_detects_duplicates_and_books_lines(): void
    {
        $entity = $this->entity();
        $bank = $this->moneyAccount($entity);
        $this->actingAs($this->owner());
        $csv = "\u{FEFF}Date;Amount;Text;Ref\n15.11.2026;-1.250,50;Office rent;R1\n16.11.2026;3000,00;Client A;R2\n";

        $this->upload($bank->id, $csv)->assertSessionHasNoErrors();
        $this->upload($bank->id, $csv)->assertSessionHasNoErrors(); // same file again

        $this->assertSame(2, BankImportRow::query()->where('status', 'pending')->count());
        // The sidebar badge counts what is waiting to be booked.
        $this->get(route('dashboard'))->assertInertia(fn ($p) => $p->where('inboxCount', 2)
            // …and each Inbox tab shows its own share.
            ->where('inboxCounts', ['bank' => 2, 'wallets' => 0, 'payments' => 0, 'drafts' => 0]));
        $this->assertSame(2, BankImportRow::query()->where('status', 'duplicate')->count());
        $rent = BankImportRow::query()->where('reference', 'R1')->where('status', 'pending')->sole();
        $this->assertSame('-1250.5', (string) BigDecimal::of($rent->amount)->strippedOfTrailingZeros());

        $this->post(route('finance.bank-inbox.book', $rent), ['category_id' => $this->account($entity, '6500')->id, 'post' => true])->assertSessionHasNoErrors();
        $entry = $rent->fresh()->journalEntry;
        $this->assertTrue($entry->isPosted());
        $this->assertSame('expense', $entry->type->value);

        // Posted: reverse first, then reopen.
        $this->post(route('finance.bank-inbox.reopen', $rent))->assertSessionHasErrors('row');

        // Income line matched to an existing posted entry instead.
        $client = BankImportRow::query()->where('reference', 'R2')->where('status', 'pending')->sole();
        $this->post(route('finance.bank-inbox.link', $client), ['journal_entry_id' => $entry->id])->assertSessionHasErrors('journal_entry_id'); // already matched
        $this->post(route('finance.bank-inbox.ignore', $client))->assertSessionHasNoErrors();
        $this->post(route('finance.bank-inbox.reopen', $client))->assertSessionHasNoErrors();
        $this->assertSame('pending', $client->fresh()->status);
    }

    public function test_bad_mappings_and_access(): void
    {
        $entity = $this->entity();
        $bank = $this->moneyAccount($entity);
        $this->actingAs($this->owner());
        $this->upload($bank->id, "Date;Amount\nnot-a-date;1\n")->assertSessionHasErrors('mapping');
        $this->upload($bank->id, "Date;Out;In\n01.11.2026;10;\n", ['amount' => null, 'debit' => 1, 'credit' => 2, 'description' => null, 'reference' => null])->assertSessionHasNoErrors();
        $this->assertSame('-10', (string) BigDecimal::of(BankImportRow::query()->sole()->amount)->strippedOfTrailingZeros());

        $outsider = $this->userWithRole(SystemRole::Manager, $this->entity('OTHER'));
        $this->actingAs($outsider);
        $this->upload($bank->id, "Date;Amount\n01.11.2026;1\n")->assertForbidden();
        $this->post(route('finance.bank-inbox.ignore', BankImportRow::query()->sole()))->assertForbidden();
        $this->get(route('finance.bank-inbox.index'))->assertInertia(fn ($p) => $p->has('rows.data', 0));
    }

    public function test_commitments_draft_on_schedule(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27 12:00'));
        $entity = $this->entity();
        $bank = $this->moneyAccount($entity);
        $owner = $this->owner();
        $this->actingAs($owner);
        $this->post(route('finance.commitments.store'), [
            'entity_id' => $entity->id, 'type' => 'expense', 'money_account_id' => $bank->id, 'category_id' => $this->account($entity, '6500')->id,
            'amount' => '900', 'description' => 'Office rent', 'every_months' => 1, 'next_date' => '2026-09-30',
            'payment_method' => 'transfer', 'creates_drafts' => true, 'responsible_ids' => [$owner->id],
        ])->assertSessionHasNoErrors();

        $this->artisan('commitments:run')->assertSuccessful(); // Sep 30 and Oct 30 are due

        $this->assertSame(2, JournalEntry::query()->where('description', 'Office rent')->count());
        $this->assertFalse(JournalEntry::query()->first()->isPosted());
        $this->assertSame('2026-11-30', Commitment::query()->sole()->next_date->toDateString());

        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame(2, JournalEntry::query()->count());

        // Categories of other entities are refused.
        $other = $this->entity('OTHER');
        $this->post(route('finance.commitments.store'), [
            'entity_id' => $entity->id, 'type' => 'expense', 'money_account_id' => $bank->id, 'category_id' => $this->account($other, '6500')->id,
            'amount' => '1', 'description' => 'x', 'every_months' => 1, 'next_date' => '2026-12-01',
            'payment_method' => 'transfer', 'responsible_ids' => [$owner->id],
        ])->assertSessionHasErrors('category_id');
    }
}
