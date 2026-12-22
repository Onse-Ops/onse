<?php

namespace Tests\Feature\Finance;

use App\Audit\ActivityRecord;
use App\Commitments\PaymentMatcher;
use App\Invoicing\Invoices;
use App\Models\BankImportRow;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\ExpectedPayment;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Which bank line or transfer paid what: sure matches confirm by themselves, the rest is asked, nothing is booked unasked. */
class PaymentMatchingTest extends LedgerTestCase
{
    private Entity $hold;

    private MoneyAccount $bank;

    private Counterparty $google;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-10 09:00'));
        $this->hold = $this->entity();
        $this->bank = $this->moneyAccount($this->hold);
        $this->google = Counterparty::query()->create(['name' => 'Google Ireland Limited', 'kind' => 'vendor']);
        $this->owner = $this->owner();
        $this->actingAs($this->owner);
    }

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        return [
            'entity_id' => $this->hold->id, 'type' => 'expense', 'description' => 'Workspace', 'counterparty_id' => $this->google->id, 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->hold, '6400')->id, 'amount' => '120', 'every_months' => 1, 'next_date' => '2026-06-12',
            'payment_method' => 'card', 'responsible_ids' => [$this->owner->id], ...$over,
        ];
    }

    private function payment(array $over = []): ExpectedPayment
    {
        $this->post(route('finance.commitments.store'), $this->payload($over))->assertSessionHasNoErrors();

        return ExpectedPayment::query()->where('commitment_id', Commitment::query()->max('id'))->orderBy('due_on')->firstOrFail();
    }

    /** @param  list<array{string, string, string}>  $lines  date, amount, text */
    private function import(array $lines): void
    {
        $csv = "Date;Amount;Text\n".implode("\n", array_map(fn (array $l) => implode(';', $l), $lines))."\n";
        $this->post(route('finance.bank-inbox.store'), [
            'money_account_id' => $this->bank->id, 'file' => UploadedFile::fake()->createWithContent('s.csv', $csv),
            'mapping' => ['delimiter' => ';', 'has_header' => true, 'date' => 0, 'date_format' => 'Y-m-d', 'amount' => 1, 'description' => 2, 'decimal' => '.'],
        ])->assertSessionHasNoErrors();
    }

    private function on(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("$day 09:00"));
    }

    /** @return array<string, mixed> */
    private function calendarRow(ExpectedPayment $p): array
    {
        $page = $this->get(route('finance.payments.index'))->assertOk()->inertiaProps();

        return collect([...$page['attention'], ...$page['upcoming'], ...$page['answered']])->firstWhere('id', $p->id);
    }

    public function test_an_import_confirms_the_payment_and_one_click_books_it(): void
    {
        $p = $this->payment();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'GOOGLE *WORKSPACE IE'], ['2026-06-13', '-120.00', 'Hotel Berlin']]);

        $p->refresh();
        $row = BankImportRow::query()->where('description', 'like', 'GOOGLE%')->sole();
        $this->assertSame(['paid', $row->id, '2026-06-13', null], [$p->status, $p->bank_import_row_id, $p->paid_on?->toDateString(), $p->resolved_by]);
        $this->assertTrue(ActivityRecord::query()->where('event', 'payment_matched')->whereNull('causer_id')->exists());
        // Confirmed, not booked: the line waits in the inbox with what it is.
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, JournalEntry::query()->count());
        $offered = collect($this->get(route('finance.bank-inbox.index'))->inertiaProps('rows.data'))->firstWhere('id', $row->id)['payment'];
        $this->assertSame(['Workspace', $this->account($this->hold, '6400')->id, $this->google->id], [$offered['name'], $offered['categoryId'], $offered['counterpartyId']]);

        $this->post(route('finance.bank-inbox.book', $row), ['category_id' => $offered['categoryId'], 'counterparty_id' => $offered['counterpartyId'], 'description' => $offered['name'], 'post' => true])->assertSessionHasNoErrors();
        $this->assertSame('booked', $row->fresh()->status);
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_amount_and_date_alone_are_only_a_suggestion(): void
    {
        $p = $this->payment();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'CARD 4242 PURCHASE'], ['2026-06-13', '-95.00', 'Google Ads'], ['2026-05-20', '-120.00', 'Google old'], ['2026-06-13', '120.00', 'Google refund']]);

        $this->assertSame('open', $p->fresh()->status);
        $row = $this->calendarRow($p);
        $this->assertSame(['CARD 4242 PURCHASE'], array_column($row['suggestions'], 'text'));

        // Only a line that fits can be picked.
        $this->put(route('finance.payments.match', $p), ['kind' => 'bank', 'id' => BankImportRow::query()->where('description', 'Google Ads')->value('id')])->assertSessionHasErrors('payment');
        $this->put(route('finance.payments.match', $p), ['kind' => 'bank', 'id' => $row['suggestions'][0]['id']])->assertSessionHasNoErrors();
        $this->assertSame(['paid', $this->owner->id], [$p->fresh()->status, $p->fresh()->resolved_by]);
    }

    public function test_two_subscriptions_at_the_same_price_are_never_guessed(): void
    {
        $a = $this->payment();
        $b = $this->payment(['description' => 'Cloud storage']);
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'GOOGLE PAYMENT']]);

        $this->assertSame(['open', 'open'], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertCount(1, $this->calendarRow($a)['suggestions']);
        // One line pays one payment.
        $id = BankImportRow::query()->value('id');
        $this->put(route('finance.payments.match', $a), ['kind' => 'bank', 'id' => $id])->assertSessionHasNoErrors();
        $this->put(route('finance.payments.match', $b), ['kind' => 'bank', 'id' => $id])->assertSessionHasErrors('payment');
        $this->assertSame([], $this->calendarRow($b)['suggestions']);
    }

    public function test_charged_twice_is_asked_not_picked(): void
    {
        $p = $this->payment();
        $this->on('2026-06-15');
        $this->import([['2026-06-12', '-120.00', 'Google Workspace'], ['2026-06-13', '-120.00', 'Google Workspace']]);

        $this->assertSame('open', $p->fresh()->status);
        $this->assertCount(2, $this->calendarRow($p)['suggestions']);
    }

    public function test_a_range_and_another_currency_fit(): void
    {
        $this->rate('USD', '0.9', '2026-06-11');
        $aws = Counterparty::query()->create(['name' => 'Amazon Web Services', 'kind' => 'vendor']);
        $usage = $this->payment(['description' => 'AWS', 'counterparty_id' => $aws->id, 'amount' => '100', 'amount_min' => '60', 'amount_max' => '200']);
        $dollars = $this->payment(['amount' => '100', 'currency_code' => 'USD']); // 90 EUR; the card's rate made it 92.10
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-187.40', 'AMAZON WEB SERVICES EMEA'], ['2026-06-13', '-92.10', 'Google Workspace']]);

        $this->assertSame(['paid', 'paid'], [$usage->fresh()->status, $dollars->fresh()->status]);
    }

    public function test_a_line_booked_for_someone_else_is_not_taken(): void
    {
        $p = $this->payment(['description' => 'Google']);
        $this->on('2026-06-14');
        $reseller = Counterparty::query()->create(['name' => 'Reseller', 'kind' => 'vendor']);
        $this->payment(['description' => 'Unrelated', 'amount' => '1']);
        $p->update(['manual_only' => true]); // keep the import from taking it first
        $this->import([['2026-06-13', '-120.00', 'Google via reseller']]);
        $row = BankImportRow::query()->sole();
        $this->post(route('finance.bank-inbox.book', $row), ['category_id' => $this->account($this->hold, '6400')->id, 'counterparty_id' => $reseller->id, 'post' => true])->assertSessionHasNoErrors();
        $p->update(['manual_only' => false]);

        app(PaymentMatcher::class)->run();
        $this->assertSame('open', $p->fresh()->status);
        $this->assertSame([], $this->calendarRow($p)['suggestions']);
    }

    public function test_what_a_person_undid_stays_undone(): void
    {
        $p = $this->payment();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'Google Workspace']]);
        $this->put(route('finance.payments.reopen', $p))->assertSessionHasNoErrors();
        app(PaymentMatcher::class)->run();

        $this->assertSame(['open', null], [$p->fresh()->status, $p->fresh()->bank_import_row_id]);
        // Still offered, in case it was right after all.
        $this->assertCount(1, $this->calendarRow($p)['suggestions']);
    }

    public function test_confirmed_by_hand_then_seen_in_the_statement(): void
    {
        $p = $this->payment();
        $this->on('2026-06-12');
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-12', 'record_amount' => '121.00'])->assertSessionHasNoErrors();
        $entry = JournalEntry::query()->sole();
        $this->assertTrue($entry->isPosted());
        $this->assertSame($entry->id, $p->fresh()->journal_entry_id);
        $this->put(route('finance.payments.reopen', $p))->assertSessionHasErrors('payment');

        $this->on('2026-06-16');
        $this->import([['2026-06-13', '-121.00', 'Google Workspace']]);
        $p->refresh();
        $this->assertSame(['paid', '2026-06-12', $this->owner->id], [$p->status, $p->paid_on?->toDateString(), $p->resolved_by], 'what the person said stays');
        // Its line is matched to the entry already there, not booked again.
        $row = BankImportRow::query()->sole();
        $this->assertSame($row->id, $p->bank_import_row_id);
        $this->assertSame($entry->id, $this->get(route('finance.bank-inbox.index'))->inertiaProps('rows.data.0.payment.entryId'));
        $this->post(route('finance.bank-inbox.link', $row), ['journal_entry_id' => $entry->id])->assertSessionHasNoErrors();
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_a_vendors_bill_stands_for_the_payment(): void
    {
        $p = $this->payment();
        $invoices = app(Invoices::class);
        $bill = fn (string $price, string $due) => $invoices->issue($invoices->saveDraft([
            'entity_id' => $this->hold->id, 'kind' => 'purchase', 'counterparty_id' => $this->google->id, 'reference' => "R$price", 'currency_code' => 'EUR', 'issue_date' => '2026-06-09', 'due_date' => $due,
            'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price' => $price, 'gl_account_id' => $this->account($this->hold, '6400')->id, 'tax_rate_id' => null]],
        ], $this->owner), $this->owner);
        $own = $bill('120', '2026-06-14');
        $other = $bill('700', '2026-06-20');

        $this->assertSame($own->id, $p->fresh()->invoice_id);
        $page = $this->get(route('finance.payments.index'))->inertiaProps();
        // The linked bill isn't listed twice; the other one is there by itself.
        $this->assertSame([$other->number], collect($page['upcoming'])->whereNull('id')->pluck('paidWith')->all());
        $this->assertSame('820', $page['totals']['expense']);
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-10', 'record_amount' => '120'])->assertSessionHasErrors('record_amount');
        $this->assertSame('open', $p->fresh()->status, 'a refused recording confirms nothing');

        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'Google Workspace']]);
        // Its line leads to the bill instead of a second expense.
        $this->assertSame($own->number, $this->get(route('finance.bank-inbox.index'))->inertiaProps('rows.data.0.payment.invoice.number'));

        $q = ExpectedPayment::query()->where('commitment_id', $p->commitment_id)->whereDate('due_on', '2026-07-12')->sole();
        $this->on('2026-07-10');
        $july = $invoices->issue($invoices->saveDraft([
            'entity_id' => $this->hold->id, 'kind' => 'purchase', 'counterparty_id' => $this->google->id, 'reference' => 'July', 'currency_code' => 'EUR', 'issue_date' => '2026-07-09', 'due_date' => '2026-07-12',
            'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price' => '120', 'gl_account_id' => $this->account($this->hold, '6400')->id, 'tax_rate_id' => null]],
        ], $this->owner), $this->owner);
        $invoices->recordPayment($july, ['money_account_id' => $this->bank->id, 'date' => '2026-07-10', 'received' => '120'], $this->owner);
        $this->assertSame(['paid', '2026-07-10'], [$q->fresh()->status, $q->fresh()->paid_on?->toDateString()]);
        $this->assertSame(3, Invoice::query()->count());
    }

    public function test_a_transfer_to_the_address_paid_before_is_known(): void
    {
        $wallet = Wallet::query()->create(['entity_id' => $this->hold->id, 'chain' => 'ethereum', 'address' => '0x'.str_repeat('a', 40), 'label' => 'Treasury', 'custodian' => 'self', 'sync_from' => '2026-01-01', 'is_active' => true]);
        $usdt = $this->moneyAccount($this->hold, 'USDT', name: 'Treasury USDT');
        $token = $wallet->tokens()->create(['token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $usdt->id]);
        $send = function (string $day, string $to, int $i) use ($wallet, $token): WalletTransaction {
            return WalletTransaction::query()->forceCreate(['wallet_id' => $wallet->id, 'wallet_token_id' => $token->id, 'tx_hash' => '0x'.str_repeat((string) $i, 64), 'log_index' => 0,
                'occurred_at' => "$day 12:00:00", 'direction' => 'out', 'from_address' => $wallet->address, 'to_address' => $to, 'amount' => '500', 'currency_code' => 'USDT', 'status' => 'pending']);
        };
        $dev = '0x'.str_repeat('b', 40);
        $p = $this->payment(['description' => 'Freelancer', 'counterparty_id' => null, 'money_account_id' => $usdt->id, 'amount' => '500', 'payment_method' => 'crypto']);

        $this->on('2026-06-13');
        $first = $send('2026-06-12', $dev, 1);
        app(PaymentMatcher::class)->run();
        $this->assertSame('open', $p->fresh()->status, 'an unknown address is only suggested');
        $this->put(route('finance.payments.match', $p), ['kind' => 'wallet', 'id' => $first->id])->assertSessionHasNoErrors();

        $this->artisan('commitments:run')->assertSuccessful();
        $this->on('2026-07-13');
        $send('2026-07-12', '0x'.str_repeat('c', 40), 2);
        $second = $send('2026-07-12', $dev, 3);
        app(PaymentMatcher::class)->run();
        $july = ExpectedPayment::query()->where('commitment_id', $p->commitment_id)->whereDate('due_on', '2026-07-12')->sole();
        $this->assertSame(['paid', $second->id], [$july->status, $july->wallet_transaction_id]);
    }

    public function test_drafts_stop_where_the_bank_data_brings_the_payment(): void
    {
        $this->import([['2026-06-01', '-1.00', 'Coffee']]);
        $cash = $this->moneyAccount($this->hold, name: 'Cash box');
        $here = $this->payment(['creates_drafts' => true])->commitment;
        $there = $this->payment(['creates_drafts' => true, 'money_account_id' => $cash->id])->commitment;
        $migration = require database_path('migrations/2027_01_04_100000_match_expected_payments.php');
        $migration->down();
        $migration->up();

        $this->assertFalse($here->fresh()->creates_drafts);
        $this->assertTrue($there->fresh()->creates_drafts);
    }

    public function test_a_posted_draft_confirms_its_payment(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $this->on('2026-06-12');
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame('open', $p->fresh()->status, 'a draft is not a payment');
        $this->post(route('finance.transactions.post', JournalEntry::query()->sole()))->assertSessionHasNoErrors();
        $this->assertSame('paid', $p->fresh()->status);
    }

    private function bill(string $price, string $due, string $issued = '2026-06-09'): Invoice
    {
        $invoices = app(Invoices::class);

        return $invoices->issue($invoices->saveDraft([
            'entity_id' => $this->hold->id, 'kind' => 'purchase', 'counterparty_id' => $this->google->id, 'reference' => "R$price-$due", 'currency_code' => 'EUR', 'issue_date' => $issued, 'due_date' => $due,
            'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price' => $price, 'gl_account_id' => $this->account($this->hold, '6400')->id, 'tax_rate_id' => null]],
        ], $this->owner), $this->owner);
    }

    /** @return array<string, mixed>|null what the bank inbox offers for its first line */
    private function offered(): ?array
    {
        return $this->get(route('finance.bank-inbox.index'))->inertiaProps('rows.data.0.payment');
    }

    public function test_a_bill_that_comes_after_the_charge_still_stands_for_it(): void
    {
        $p = $this->payment();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'Google Workspace']]);
        $this->assertSame('paid', $p->fresh()->status);
        $bill = $this->bill('120', '2026-06-14', '2026-06-13');

        $this->assertSame($bill->id, $p->fresh()->invoice_id);
        $this->assertSame($bill->number, $this->offered()['invoice']['number'], 'the bill books the cost already');
    }

    public function test_a_bill_does_not_stand_for_a_payment_already_recorded(): void
    {
        $p = $this->payment();
        $this->on('2026-06-12');
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-12', 'record_amount' => '120'])->assertSessionHasNoErrors();
        $this->bill('120', '2026-06-14');
        $this->on('2026-06-14');
        $this->import([['2026-06-12', '-120.00', 'Google Workspace']]);

        $this->assertNull($p->fresh()->invoice_id);
        $this->assertSame([null, $p->fresh()->journal_entry_id], [$this->offered()['invoice'], $this->offered()['entryId']]);
    }

    public function test_a_line_for_a_bill_paid_by_hand_is_matched_to_that_payment(): void
    {
        $this->payment();
        $bill = $this->bill('120', '2026-06-14');
        $this->on('2026-06-14');
        $paid = app(Invoices::class)->recordPayment($bill, ['money_account_id' => $this->bank->id, 'date' => '2026-06-13', 'received' => '120'], $this->owner);
        $this->import([['2026-06-13', '-120.00', 'Google Workspace']]);

        $offered = $this->offered();
        $this->assertSame([null, $paid->journal_entry_id], [$offered['invoice'], $offered['entryId']]);
        $this->post(route('finance.bank-inbox.link', BankImportRow::query()->sole()), ['journal_entry_id' => $offered['entryId']])->assertSessionHasNoErrors();
    }

    public function test_a_bill_due_later_in_the_calendar_is_not_counted_twice(): void
    {
        $p = $this->payment(['next_date' => '2026-07-05']);
        $bill = $this->bill('120', '2026-07-05');

        $this->assertSame($bill->id, $p->fresh()->invoice_id);
        $this->assertSame('120', $this->get(route('finance.payments.index'))->inertiaProps('totals.expense'));
    }

    public function test_a_bill_that_fits_payments_of_two_accounts_is_not_guessed(): void
    {
        $a = $this->payment();
        $b = $this->payment(['description' => 'Cloud storage', 'money_account_id' => $this->moneyAccount($this->hold, name: 'Second')->id]);
        $this->bill('120', '2026-06-14');
        $this->on('2026-06-14');
        // A run for one account still knows of the other's payment.
        $this->import([['2026-06-13', '-1.00', 'Coffee']]);

        $this->assertSame([null, null], [$a->fresh()->invoice_id, $b->fresh()->invoice_id]);
    }

    public function test_an_undone_payment_still_competes_for_the_line(): void
    {
        $a = $this->payment();
        $b = $this->payment(['description' => 'Cloud storage']);
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'GOOGLE PAYMENT']]);
        $this->put(route('finance.payments.match', $a), ['kind' => 'bank', 'id' => BankImportRow::query()->value('id')])->assertSessionHasNoErrors();
        $this->put(route('finance.payments.reopen', $a))->assertSessionHasNoErrors();
        app(PaymentMatcher::class)->run();

        $this->assertSame(['open', 'open'], [$a->fresh()->status, $b->fresh()->status]);
    }

    public function test_recording_is_refused_while_a_line_could_be_it(): void
    {
        $p = $this->payment();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'CARD 4242 PURCHASE']]);

        $this->assertFalse($this->calendarRow($p)['canRecord']);
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-13', 'record_amount' => '120'])->assertSessionHasErrors('record_amount');
        $this->assertSame(['open', 0], [$p->fresh()->status, JournalEntry::query()->count()]);
        // Saying it was paid books nothing, so that stays possible.
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-13'])->assertSessionHasNoErrors();
    }

    public function test_a_line_is_matched_to_the_commitments_own_draft_not_booked_beside_it(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $this->on('2026-06-12');
        $this->artisan('commitments:run')->assertSuccessful();
        $draft = JournalEntry::query()->sole();
        $this->on('2026-06-14');
        $this->import([['2026-06-12', '-120.00', 'Google Workspace']]);
        $this->assertSame('paid', $p->fresh()->status);
        $this->assertSame($draft->id, $this->offered()['entryId']);

        $this->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
        $this->post(route('finance.bank-inbox.link', BankImportRow::query()->sole()), ['journal_entry_id' => $this->offered()['entryId']])->assertSessionHasNoErrors();
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_a_draft_posted_after_the_answer_is_remembered_for_the_line(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $this->on('2026-06-12');
        $this->artisan('commitments:run')->assertSuccessful();
        $draft = JournalEntry::query()->sole();
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-12'])->assertSessionHasNoErrors();
        $this->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
        $this->on('2026-07-13');
        $this->artisan('commitments:run')->assertSuccessful();
        $this->import([['2026-06-12', '-120.00', 'Google Workspace']]);

        $this->assertSame($draft->id, $this->offered()['entryId']);
    }

    public function test_no_draft_for_a_payment_its_line_already_brought(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $this->on('2026-06-11');
        $this->import([['2026-06-11', '-120.00', 'Google Workspace']]);
        $this->assertSame('paid', $p->fresh()->status);
        $this->on('2026-06-12');
        $this->artisan('commitments:run')->assertSuccessful();

        $this->assertSame(0, JournalEntry::query()->count());
        $this->assertSame('2026-07-12', $p->commitment->fresh()->next_date->toDateString());
    }

    public function test_an_invoice_action_does_not_go_through_the_statement_lines(): void
    {
        $this->payment();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-5.00', 'Coffee']]);
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $this->bill('700', '2026-06-20');

        $this->assertSame([], array_values(array_filter($queries, fn (string $sql) => str_contains($sql, 'from "bank_import_rows"') && ! str_contains($sql, '"id" in'))));
    }

    public function test_a_skipped_payment_does_not_hide_its_open_bill(): void
    {
        $p = $this->payment();
        $bill = $this->bill('120', '2026-06-14');
        $this->put(route('finance.payments.skip', $p))->assertSessionHasNoErrors();

        $page = $this->get(route('finance.payments.index'))->inertiaProps();
        $this->assertSame([$bill->number], collect($page['upcoming'])->whereNull('id')->pluck('paidWith')->all());
    }

    public function test_a_linked_bill_says_how_much_is_due(): void
    {
        $p = $this->payment(['amount' => '100', 'amount_min' => '60', 'amount_max' => '200']);
        $this->bill('187', '2026-06-14');

        $row = $this->calendarRow($p);
        $this->assertSame(['187', false], [$row['amount'], $row['varies']]);
        $page = $this->get(route('finance.payments.index'))->inertiaProps();
        $this->assertSame(['187', '187'], [$page['totals']['expense'], $page['accounts'][0]['needed']]);
    }

    public function test_undoing_a_payment_by_the_wrong_bill_lets_go_of_the_bill(): void
    {
        $p = $this->payment();
        $bill = $this->bill('120', '2026-06-14');
        app(Invoices::class)->recordPayment($bill, ['money_account_id' => $this->bank->id, 'date' => '2026-06-10', 'received' => '120'], $this->owner);
        $this->assertSame(['paid', $bill->id], [$p->fresh()->status, $p->fresh()->invoice_id]);
        $this->put(route('finance.payments.reopen', $p))->assertSessionHasNoErrors();
        app(PaymentMatcher::class)->run();

        $this->assertSame(['open', null], [$p->fresh()->status, $p->fresh()->invoice_id]);
    }

    public function test_undoing_an_answer_nobody_matched_leaves_it_to_the_matcher(): void
    {
        $p = $this->payment();
        $this->put(route('finance.payments.skip', $p))->assertSessionHasNoErrors();
        $this->put(route('finance.payments.reopen', $p))->assertSessionHasNoErrors();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'Google Workspace']]);

        $this->assertSame('paid', $p->fresh()->status);
    }

    private function draftOf(ExpectedPayment $p): JournalEntry
    {
        $this->on('2026-06-12');
        $this->artisan('commitments:run')->assertSuccessful();

        return $p->commitment->fresh()->lastEntry;
    }

    public function test_a_draft_moved_to_the_day_it_was_paid_still_confirms(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $draft = $this->draftOf($p);
        $this->on('2026-06-14');
        $form = ['entity_id' => $this->hold->id, 'date' => '2026-06-13', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->hold, '6400')->id, 'amount' => '120', 'counterparty_id' => $this->google->id, 'description' => 'Workspace'];
        $this->put(route('finance.transactions.update', $draft), [...$form, 'post' => false])->assertSessionHasNoErrors();
        $this->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
        $this->assertSame(['paid', '2026-06-13'], [$p->fresh()->status, $p->fresh()->paid_on?->toDateString()]);

        $this->import([['2026-06-13', '-120.00', 'Google Workspace']]);
        $this->assertSame($draft->id, $this->offered()['entryId']);
    }

    public function test_a_draft_posted_from_its_form_confirms_right_away(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $draft = $this->draftOf($p);
        $this->put(route('finance.transactions.update', $draft), ['entity_id' => $this->hold->id, 'date' => '2026-06-12', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->hold, '6400')->id,
            'amount' => '120', 'counterparty_id' => $this->google->id, 'description' => 'Workspace', 'post' => true])->assertSessionHasNoErrors();

        $this->assertTrue($draft->fresh()->isPosted());
        $this->assertSame('paid', $p->fresh()->status);
    }

    public function test_reversing_the_entry_that_confirmed_a_payment_opens_it_again(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $draft = $this->draftOf($p);
        $this->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
        $this->assertSame('paid', $p->fresh()->status);
        $this->post(route('finance.transactions.reverse', $draft), ['reason' => 'Posted by mistake'])->assertSessionHasNoErrors();
        app(PaymentMatcher::class)->run();

        $this->assertSame(['open', null], [$p->fresh()->status, $p->fresh()->journal_entry_id]);
        // Nothing to undo by hand, so its line may still confirm it.
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'Google Workspace']]);
        $this->assertSame('paid', $p->fresh()->status);
    }

    public function test_a_hand_confirmation_can_be_undone_while_the_draft_waits(): void
    {
        $p = $this->payment(['creates_drafts' => true]);
        $draft = $this->draftOf($p);
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-12'])->assertSessionHasNoErrors();
        $this->put(route('finance.payments.reopen', $p))->assertSessionHasNoErrors();
        $this->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();

        $this->assertSame('paid', $p->fresh()->status);
    }

    public function test_a_line_booked_for_someone_else_gives_the_payment_back(): void
    {
        $p = $this->payment();
        $this->on('2026-06-14');
        $this->import([['2026-06-13', '-120.00', 'Google via reseller']]);
        $this->assertSame('paid', $p->fresh()->status);
        $reseller = Counterparty::query()->create(['name' => 'Reseller', 'kind' => 'vendor']);
        $this->post(route('finance.bank-inbox.book', BankImportRow::query()->sole()), ['category_id' => $this->account($this->hold, '6400')->id, 'counterparty_id' => $reseller->id, 'post' => true])->assertSessionHasNoErrors();

        $this->assertSame(['open', null, null], [$p->fresh()->status, $p->fresh()->bank_import_row_id, $p->fresh()->paid_on]);
        $this->import([['2026-06-14', '-120.00', 'Google Workspace']]);
        $this->assertSame('paid', $p->fresh()->status);
    }

    public function test_a_line_that_pays_another_bill_does_not_confirm(): void
    {
        $p = $this->payment(['amount' => '100', 'amount_min' => '60', 'amount_max' => '200']);
        $other = $this->bill('150', '2026-07-01');
        $this->on('2026-06-14');
        $row = BankImportRow::query();
        $this->import([['2026-06-13', '-150.00', 'CARD 4242']]);
        app(Invoices::class)->recordPayment($other, ['money_account_id' => $this->bank->id, 'date' => '2026-06-13', 'received' => '150', 'bank_import_row_id' => $row->sole()->id], $this->owner);

        $this->assertSame('open', $p->fresh()->status);
        $this->assertCount(1, $this->calendarRow($p)['suggestions'], 'a person may still say so');
    }

    public function test_the_calendar_does_not_reread_years_of_statements(): void
    {
        $old = $this->payment();
        $old->forceFill(['due_on' => '2025-01-12'])->save();
        $from = [];
        DB::listen(function ($q) use (&$from) {
            if (str_starts_with($q->sql, 'select * from "bank_import_rows"')) {
                $from = [...$from, ...$q->bindings];
            }
        });
        $this->calendarRow($old);

        $this->assertNotContains('2025-01-07', $from);
    }

    public function test_drafts_go_on_where_the_wallet_is_no_longer_synced(): void
    {
        $usdt = $this->moneyAccount($this->hold, 'USDT', name: 'Old USDT');
        $wallet = Wallet::query()->create(['entity_id' => $this->hold->id, 'chain' => 'ethereum', 'address' => '0x'.str_repeat('d', 40), 'label' => 'Old', 'custodian' => 'self', 'sync_from' => '2026-01-01', 'is_active' => false]);
        $wallet->tokens()->create(['token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $usdt->id]);
        $c = $this->payment(['creates_drafts' => true, 'money_account_id' => $usdt->id])->commitment;
        $migration = require database_path('migrations/2027_01_04_100000_match_expected_payments.php');
        $migration->down();
        $migration->up();

        $this->assertTrue($c->fresh()->creates_drafts);
    }
}
