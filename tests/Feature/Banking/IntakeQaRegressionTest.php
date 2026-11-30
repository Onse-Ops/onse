<?php

namespace Tests\Feature\Banking;

use App\Enums\JournalType;
use App\Ledger\Ledger;
use App\Ledger\Operations\RecordCashflow;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

/** Bank statement intake (CSV import, duplicates, matching, booking) — data-intake QA. */
class IntakeQaRegressionTest extends LedgerTestCase
{
    private const MAP = ['delimiter' => ',', 'has_header' => true, 'date' => 0, 'date_format' => 'Y-m-d', 'amount' => 1, 'description' => 2, 'reference' => 3, 'decimal' => '.'];

    /** @param array<string, mixed> $mapping */
    private function upload(MoneyAccount $account, string $csv, array $mapping = self::MAP): TestResponse
    {
        return $this->post(route('finance.bank-inbox.store'), [
            'money_account_id' => $account->id,
            'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
            'mapping' => $mapping,
        ]);
    }

    /** @return list<array{string, string, string|null}> date, amount, status */
    private function rows(MoneyAccount $account): array
    {
        return BankImportRow::query()->where('money_account_id', $account->id)->orderBy('id')->get()
            ->map(fn (BankImportRow $r) => [$r->date->toDateString(), (string) BigDecimal::of($r->amount)->strippedOfTrailingZeros(), $r->status])->all();
    }

    private function income(Entity $e, MoneyAccount $bank, string $amount, string $date): JournalEntry
    {
        return app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $e->id, 'date' => $date, 'money_account_id' => $bank->id, 'category_id' => $this->account($e, '4200')->id,
            'amount' => $amount, 'description' => 'Client',
        ], $this->owner(), true);
    }

    public function test_monobank_and_revolut_dates_with_time_and_revolut_fee(): void
    {
        $e = $this->entity('UA', 'UAH');
        $mono = $this->moneyAccount($e, 'UAH', name: 'Monobank');
        $this->actingAs($this->owner());
        $csv = "\u{FEFF}\"Дата i час операції\",\"Деталі операції\",MCC,\"Сума в валюті картки (UAH)\"\n"
            ."\"15.11.2026 10:23:45\",\"Сільпо, Київ\",5411,-1234.56\n"
            ."\"16.11.2026 09:00\",\"Від: ТОВ Ромашка\",4829,25000.00\n";
        $this->upload($mono, $csv, ['delimiter' => ',', 'has_header' => true, 'date' => 0, 'date_format' => 'd.m.Y', 'amount' => 3, 'description' => 1, 'decimal' => '.'])->assertSessionHasNoErrors();
        $this->assertSame([['2026-11-15', '-1234.56', 'pending'], ['2026-11-16', '25000', 'pending']], $this->rows($mono));

        $pt = $this->entity('PT');
        $rev = $this->moneyAccount($pt, 'EUR', name: 'Revolut');
        $csv = "Type,Product,Started Date,Completed Date,Description,Amount,Fee,Currency,State,Balance\n"
            ."CARD_PAYMENT,Current,2026-11-03 14:22:10,2026-11-04 09:01:00,Figma,-45.00,0.00,EUR,COMPLETED,9955.00\n"
            ."TOPUP,Current,2026-11-05 08:00:00,2026-11-05T08:00:05Z,Payment from ACME,1500.00,0.00,EUR,COMPLETED,11455.00\n"
            ."TRANSFER,Current,2026-11-06 10:00:00,2026-11-06 10:00:00,To John,-200.00,0.50,EUR,COMPLETED,11254.50\n";
        $this->upload($rev, $csv, ['delimiter' => ',', 'has_header' => true, 'date' => 3, 'date_format' => 'Y-m-d', 'amount' => 5, 'fee' => 6, 'description' => 4, 'decimal' => '.'])->assertSessionHasNoErrors();
        // The fee is money out on top of the transfer: -200.00 - 0.50.
        $this->assertSame([['2026-11-04', '-45', 'pending'], ['2026-11-05', '1500', 'pending'], ['2026-11-06', '-200.5', 'pending']], $this->rows($rev));
        $this->assertSame(6, BankImport::query()->latest('id')->firstOrFail()->mapping['fee']);

        // Still strict about the date itself.
        $this->upload($rev, "D,A\n2026-11-31 10:00:00,1\n", ['delimiter' => ',', 'has_header' => true, 'date' => 0, 'date_format' => 'Y-m-d', 'amount' => 1, 'decimal' => '.'])->assertSessionHasErrors('mapping');
        $this->upload($rev, "D,A\n2026-11-03 garbage,1\n", ['delimiter' => ',', 'has_header' => true, 'date' => 0, 'date_format' => 'Y-m-d', 'amount' => 1, 'decimal' => '.'])->assertSessionHasErrors('mapping');
    }

    public function test_overlapping_statement_flags_only_as_many_duplicates_as_were_known(): void
    {
        $bank = $this->moneyAccount($this->entity());
        $this->actingAs($this->owner());
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-01,-900.00,Rent,R1\n2026-11-05,-3.50,Coffee,\n2026-11-05,-3.50,Coffee,\n2026-11-10,1000.00,Client,R2\n")->assertSessionHasNoErrors();
        // Nov 5 really had three coffees; file 1 was cut off before the third.
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-05,-3.50,Coffee,\n2026-11-05,-3.5,Coffee,\n2026-11-05,-3.50,Coffee,\n2026-11-10,1000,Client,R2\n2026-11-15,-45.00,Figma,R3\n")->assertSessionHasNoErrors();

        $second = BankImport::query()->latest('id')->firstOrFail();
        $this->assertSame(3, $second->duplicates_count);
        $this->assertSame(['duplicate', 'duplicate', 'pending', 'duplicate', 'pending'], $second->rows()->orderBy('id')->pluck('status')->all());

        // A third copy: everything is known now (the pending third coffee counts).
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-05,-3.50,Coffee,\n2026-11-05,-3.50,Coffee,\n2026-11-05,-3.50,Coffee,\n2026-11-05,-3.50,Coffee,\n")->assertSessionHasNoErrors();
        $this->assertSame(['duplicate', 'duplicate', 'duplicate', 'pending'], BankImport::query()->latest('id')->firstOrFail()->rows()->orderBy('id')->pluck('status')->all());
    }

    public function test_match_needs_same_sign_amount_and_a_nearby_date(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        $this->actingAs($this->owner());
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-20,1250.50,ACME,INV-1\n2026-11-20,-1250.50,Refund,INV-2\n")->assertSessionHasNoErrors();
        [$in, $out] = BankImportRow::query()->orderBy('id')->get()->all();
        $link = fn (BankImportRow $r, JournalEntry $entry) => $this->post(route('finance.bank-inbox.link', $r), ['journal_entry_id' => $entry->id]);

        $link($in, $this->income($e, $bank, '5', '2026-11-20'))->assertSessionHasErrors('journal_entry_id'); // amount
        $right = $this->income($e, $bank, '1250.50', '2026-11-18');
        $link($out, $right)->assertSessionHasErrors('journal_entry_id'); // direction
        $link($in, $this->income($e, $bank, '1250.50', '2026-11-01'))->assertSessionHasErrors('journal_entry_id'); // 19 days away

        $reversed = $this->income($e, $bank, '1250.50', '2026-11-20');
        app(Ledger::class)->reverse($reversed, CarbonImmutable::parse('2026-11-21'), $this->owner(), 'wrong');
        $link($in, $reversed)->assertSessionHasErrors('journal_entry_id');
        $link($in, JournalEntry::query()->where('reversal_of_id', $reversed->id)->sole())->assertSessionHasErrors('journal_entry_id');

        $link($in, $right)->assertSessionHasNoErrors();
        $this->assertSame($right->id, $in->fresh()->journal_entry_id);
    }

    public function test_possible_duplicate_needs_explicit_confirmation_to_book(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e);
        $this->actingAs($this->owner());
        $csv = "Date,Amount,Text,Ref\n2026-11-03,-45.00,Figma,R3\n";
        $this->upload($bank, $csv)->assertSessionHasNoErrors();
        $this->upload($bank, $csv)->assertSessionHasNoErrors();
        $dup = BankImportRow::query()->where('status', 'duplicate')->sole();
        $book = ['category_id' => $this->account($e, '6400')->id, 'post' => true];

        $this->post(route('finance.bank-inbox.book', $dup), $book)->assertSessionHasErrors('confirm_duplicate');
        $this->assertSame('duplicate', $dup->fresh()->status);

        $this->post(route('finance.bank-inbox.book', $dup), [...$book, 'confirm_duplicate' => true])->assertSessionHasNoErrors();
        $this->assertSame('booked', $dup->fresh()->status);

        $this->get(route('finance.bank-inbox.index', ['status' => 'duplicate']))->assertOk();
    }

    public function test_line_can_be_booked_as_transfer_between_own_accounts(): void
    {
        $e = $this->entity();
        $bank = $this->moneyAccount($e, name: 'Revolut');
        $wise = $this->moneyAccount($e, 'USD', name: 'Wise USD');
        $savings = $this->moneyAccount($e, name: 'Savings');
        $this->actingAs($this->owner());
        $this->upload($bank, "Date,Amount,Text,Ref\n2026-11-05,-500.00,Top up Wise,T1\n2026-11-06,200.00,From savings,T2\n")->assertSessionHasNoErrors();
        [$out, $in] = BankImportRow::query()->orderBy('id')->get()->all();

        // Different currency: the amount received is needed.
        $this->post(route('finance.bank-inbox.book', $out), ['kind' => 'transfer', 'other_account_id' => $wise->id, 'post' => true])->assertSessionHasErrors('amount_other');
        $this->post(route('finance.bank-inbox.book', $out), ['kind' => 'transfer', 'other_account_id' => $wise->id, 'amount_other' => '540', 'rate_other' => '0.92', 'post' => true])->assertSessionHasNoErrors();
        $entry = $out->fresh()->journalEntry;
        $this->assertSame(JournalType::Transfer, $entry->type);
        $this->assertTrue(BigDecimal::of($entry->lines()->where('gl_account_id', $bank->gl_account_id)->value('credit'))->isEqualTo('500'));
        $this->assertTrue(BigDecimal::of($entry->lines()->where('gl_account_id', $wise->gl_account_id)->value('amount'))->isEqualTo('540'));
        // 540 × 0.92 = 496.80 received for 500 sent → 3.20 FX loss.
        $this->assertTrue(BigDecimal::of($entry->lines()->where('gl_account_id', $this->account($e, '7100')->id)->value('debit'))->isEqualTo('3.2'));

        $this->post(route('finance.bank-inbox.book', $in), ['kind' => 'transfer', 'other_account_id' => $savings->id])->assertSessionHasNoErrors();
        $draft = $in->fresh()->journalEntry;
        $this->assertFalse($draft->isPosted());
        $this->assertTrue(BigDecimal::of($draft->lines()->where('gl_account_id', $bank->gl_account_id)->value('debit'))->isEqualTo('200'));
        $this->assertTrue(BigDecimal::of($draft->lines()->where('gl_account_id', $savings->gl_account_id)->value('credit'))->isEqualTo('200'));

        // Another entity's account is refused.
        $this->post(route('finance.bank-inbox.reopen', $in))->assertSessionHasNoErrors();
        $other = $this->moneyAccount($this->entity('OTH'), name: 'Other');
        $this->post(route('finance.bank-inbox.book', $in), ['kind' => 'transfer', 'other_account_id' => $other->id])->assertSessionHasErrors('other_account_id');
    }
}
