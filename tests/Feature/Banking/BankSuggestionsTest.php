<?php

namespace Tests\Feature\Banking;

use App\Banking\BankInbox;
use App\Enums\SystemRole;
use App\Ledger\EntryChanges;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\BankInboxTool;
use App\Mcp\Tools\BookBankLinesTool;
use App\Models\AccountingPeriod;
use App\Models\BankImportRow;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\ExpectedPayment;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use Brick\Math\BigDecimal;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Finance\LedgerTestCase;

class BankSuggestionsTest extends LedgerTestCase
{
    private Entity $a;

    private MoneyAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->entity('ALPHA');
        $this->bank = $this->moneyAccount($this->a);
        $this->actingAs($this->owner());
    }

    private function line(string $amount, string $text, ?string $payee = null, ?MoneyAccount $account = null, string $date = '2026-11-15', array $mapping = []): BankImportRow
    {
        static $n = 0;
        $import = app(BankInbox::class)->importLines($account ?? $this->bank, [['date' => $date, 'amount' => $amount, 'description' => $text, 'reference' => 'T'.++$n, 'counterparty' => $payee]], 's.csv', $mapping, auth()->user());

        return $import->rows()->sole();
    }

    private function book(BankImportRow $row, string $code, ?int $counterpartyId = null): JournalEntry
    {
        $this->post(route('finance.bank-inbox.book', $row), ['category_id' => $this->account($row->moneyAccount->entity, $code)->id, 'counterparty_id' => $counterpartyId, 'post' => true])->assertSessionHasNoErrors();

        return $row->refresh()->journalEntry;
    }

    /** @return array<string, mixed>|null */
    private function suggestion(BankImportRow $row): ?array
    {
        $rows = $this->get(route('finance.bank-inbox.index', ['status' => $row->refresh()->status]))->assertOk()->viewData('page')['props']['rows']['data'];

        return collect($rows)->firstWhere('id', $row->id)['suggestion'];
    }

    public function test_the_category_of_the_same_payee_is_suggested_with_its_reason(): void
    {
        $figma = Counterparty::query()->create(['name' => 'Figma Inc', 'kind' => 'vendor']);
        $this->book($this->line('-10', 'CARD 4421 FIGMA 12/10 REF 991'), '6400', $figma->id);
        $this->book($this->line('-12', 'Card 8800 Figma 12/11 ref 1002'), '6400', $figma->id);
        $this->book($this->line('-14', 'CARD 4421 FIGMA 30/11 REF 7'), '6500');

        $waiting = $this->line('-15', 'CARD 1 FIGMA 12/12 REF 12345');
        $this->assertSame([
            'categoryId' => $this->account($this->a, '6400')->id, 'category' => $this->account($this->a, '6400')->label(),
            'counterpartyId' => $figma->id, 'counterparty' => 'Figma Inc', 'count' => 2, 'of' => 3, 'rule' => null, 'ruleAuto' => false, 'refund' => false,
        ], $this->suggestion($waiting));

        $this->assertNull($this->suggestion($this->line('-15', 'CARD 1 LIDL')));
        $this->assertNull($this->suggestion($this->line('-15', '12345 / 99')), 'nothing names the payee');
        foreach (['Card payment 4421-991', 'COMPRA CARTÃO 12', 'Оплата карткою 77'] as $generic) {
            $this->book($this->line('-5', $generic), '6400');
            $this->assertNull($this->suggestion($this->line('-5', $generic)), "$generic says nothing about whom");
        }
        // The bank's own payee field comes before the text.
        $this->book($this->line('-9', 'some text', 'Lidl Lisboa 0042'), '6500');
        $this->assertSame($this->account($this->a, '6500')->id, $this->suggestion($this->line('-7', 'other words', 'LIDL LISBOA 0077'))['categoryId']);
        // Nothing was booked by suggesting.
        $this->assertSame('pending', $waiting->fresh()->status);
    }

    public function test_half_is_not_enough_and_transfers_count_as_lines(): void
    {
        $this->book($this->line('-10', 'Amazon'), '6400');
        $this->book($this->line('-10', 'Amazon'), '6500');
        $this->assertNull($this->suggestion($this->line('-10', 'Amazon')));

        $savings = $this->moneyAccount($this->a, name: 'Savings');
        $this->book($this->line('-10', 'Revolut'), '6400');
        foreach ([1, 2] as $_) {
            $this->post(route('finance.bank-inbox.book', $this->line('-50', 'Revolut')), ['kind' => 'transfer', 'other_account_id' => $savings->id, 'post' => true])->assertSessionHasNoErrors();
        }
        $this->assertNull($this->suggestion($this->line('-10', 'Revolut')));
    }

    public function test_other_books_reversed_entries_and_closed_categories_are_left_out(): void
    {
        $other = $this->moneyAccount($this->entity('BETA'));
        $this->book($this->line('-10', 'Figma', account: $other), '6400');
        $this->assertNull($this->suggestion($this->line('-10', 'Figma')));

        $entry = $this->book($this->line('-10', 'Notion'), '6400');
        $waiting = $this->line('-10', 'Notion');
        $this->assertNotNull($this->suggestion($waiting));
        $category = $this->account($this->a, '6400');
        $category->update(['is_active' => false]);
        $this->assertNull($this->suggestion($waiting));
        $category->update(['is_active' => true]);
        app(EntryChanges::class)->reverse($entry, null, auth()->user(), 'mistake');
        $this->assertNull($this->suggestion($waiting));
    }

    public function test_who_cannot_book_gets_no_suggestion(): void
    {
        $this->book($this->line('-10', 'Figma'), '6400');
        $waiting = $this->line('-10', 'Figma');
        $this->actingAs($this->userWithRole(SystemRole::Auditor));
        $this->assertNull($this->suggestion($waiting));
    }

    public function test_a_refund_lowers_the_cost_it_came_from(): void
    {
        $this->book($this->line('-100', 'Zara'), '6400');
        $back = $this->line('30', 'Zara');
        $s = $this->suggestion($back);
        $this->assertTrue($s['refund']);

        $entry = $this->book($back, '6400');
        $this->assertSame('income', $entry->type->value);
        $lines = JournalLine::query()->where('gl_account_id', $this->account($this->a, '6400')->id)->get();
        $net = $lines->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit)->minus($l->credit), BigDecimal::zero());
        $this->assertTrue($net->isEqualTo(70));
        $this->assertTrue($this->suggestion($this->line('5', 'Zara'))['refund'], 'still a cost, now known from money in');

        // The income form takes one too; a cost can't go to an income category.
        $form = fn (string $type, string $code) => $this->post(route('finance.transactions.store', $type), ['entity_id' => $this->a->id, 'date' => '2026-11-20', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->a, $code)->id, 'amount' => '5', 'description' => 'x', 'post' => true]);
        $form('income', '6400')->assertSessionHasNoErrors();
        $form('expense', '4100')->assertSessionHasErrors('category_id');
        $this->post(route('finance.bank-inbox.book', $this->line('-5', 'q')), ['category_id' => $this->account($this->a, '4100')->id])->assertSessionHasErrors('category_id');
    }

    public function test_many_lines_are_booked_each_on_its_own(): void
    {
        $vendor = Counterparty::query()->create(['name' => 'V', 'kind' => 'vendor']);
        $good = $this->line('-10', 'one');
        $closed = $this->line('-20', 'two', date: '2026-10-10');
        AccountingPeriod::query()->create(['entity_id' => $this->a->id, 'month' => '2026-10-01'])->forceFill(['locked_at' => now()])->save();
        $wrong = $this->line('-30', 'three');
        $draft = $this->line('40', 'four');
        $category = fn (string $code) => $this->account($this->a, $code)->id;

        $this->post(route('finance.bank-inbox.book-many'), ['post' => true, 'rows' => [
            ['id' => $wrong->id, 'category_id' => $category('4100')],
            ['id' => $closed->id, 'category_id' => $category('6400')],
            ['id' => $good->id, 'category_id' => $category('6400'), 'counterparty_id' => $vendor->id],
        ]])->assertSessionHasNoErrors()->assertInertiaFlash('toast.type', 'warning')
            ->assertInertiaFlash("notBooked.{$wrong->id}")->assertInertiaFlash("notBooked.{$closed->id}")->assertInertiaFlashMissing("notBooked.{$good->id}");
        $this->assertSame(['booked', 'pending', 'pending'], [$good->refresh()->status, $closed->refresh()->status, $wrong->refresh()->status]);
        $this->assertTrue($good->journalEntry->isPosted());
        $this->assertSame($vendor->id, $good->journalEntry->meta['counterparty_id']);
        $this->assertSame(1, JournalEntry::query()->count(), 'a failed line leaves nothing behind');

        $this->post(route('finance.bank-inbox.book-many'), ['rows' => [['id' => $draft->id, 'category_id' => $category('4100')]]])->assertInertiaFlash('toast.type', 'success');
        $this->assertFalse($draft->refresh()->journalEntry->isPosted());
    }

    public function test_many_refuses_duplicates_and_what_is_in_the_books_already(): void
    {
        $csv = [['date' => '2026-11-15', 'amount' => '-5', 'description' => 'd', 'reference' => 'SAME', 'counterparty' => null]];
        app(BankInbox::class)->importLines($this->bank, $csv, 'a', [], auth()->user());
        $duplicate = app(BankInbox::class)->importLines($this->bank, $csv, 'b', [], auth()->user())->rows()->sole();
        $paid = $this->line('-50', 'Rent');
        $entry = $this->book($this->line('-50', 'Recorded'), '6500');
        $this->expect($paid, $entry);

        $this->post(route('finance.bank-inbox.book-many'), ['post' => true, 'rows' => array_map(fn (int $id) => ['id' => $id, 'category_id' => $this->account($this->a, '6500')->id], [$duplicate->id, $paid->id])])
            ->assertInertiaFlash("notBooked.{$duplicate->id}")->assertInertiaFlash("notBooked.{$paid->id}");
        $this->assertSame(['duplicate', 'pending'], [$duplicate->refresh()->status, $paid->refresh()->status]);
    }

    public function test_a_line_found_to_pay_something_while_booking_the_others_is_left(): void
    {
        $first = $this->line('-10', 'one');
        $second = $this->line('-50', 'two');
        $entry = $this->book($this->line('-50', 'Recorded'), '6500');
        // Booking the first line is what connects the second to its payment.
        BankImportRow::updated(function (BankImportRow $r) use ($first, $second, $entry) {
            if ($r->id === $first->id) {
                $this->expect($second, $entry);
            }
        });

        $this->post(route('finance.bank-inbox.book-many'), ['post' => true, 'rows' => array_map(fn (int $id) => ['id' => $id, 'category_id' => $this->account($this->a, '6500')->id], [$first->id, $second->id])])
            ->assertInertiaFlash("notBooked.{$second->id}");
        $this->assertSame(['booked', 'pending'], [$first->refresh()->status, $second->refresh()->status]);
    }

    public function test_an_unexpected_error_on_one_line_does_not_stop_the_others(): void
    {
        $lines = [$this->line('-10', 'one'), $this->line('-20', 'two'), $this->line('-30', 'three')];
        JournalEntry::creating(function (JournalEntry $e) {
            if ($e->description === 'two') {
                throw new RuntimeException('mail server down');
            }
        });

        $this->post(route('finance.bank-inbox.book-many'), ['post' => true, 'rows' => array_map(fn (BankImportRow $r) => ['id' => $r->id, 'category_id' => $this->account($this->a, '6500')->id], $lines)])
            ->assertInertiaFlash("notBooked.{$lines[1]->id}")->assertInertiaFlash('toast.type', 'warning');
        $this->assertSame(['booked', 'pending', 'booked'], array_map(fn (BankImportRow $r) => $r->refresh()->status, $lines));
    }

    public function test_a_line_saved_before_the_error_counts_as_booked(): void
    {
        $line = $this->line('-1500', 'big');
        $user = auth()->user();
        // The approvers' mail goes out after the line is saved.
        JournalEntry::created(fn () => DB::afterCommit(fn () => throw new RuntimeException('mail server down')));

        $result = app(BankInbox::class)->bookMany([$line->id => ['category_id' => $this->account($this->a, '6500')->id, 'counterparty_id' => null]], $user, true);
        $this->assertSame(['booked' => 1, 'failed' => []], $result);
        $this->assertSame('booked', $line->refresh()->status);
    }

    public function test_a_mail_outage_does_not_touch_lines_above_the_approval_limit(): void
    {
        $this->a->update(['expense_approval_threshold' => '1000']);
        $this->userWithRole(SystemRole::Finance, $this->a);
        $big = $this->line('-1500', 'big');
        $failed = $matched = false;
        Notification::shouldReceive('send')->once()->andReturnUsing(function () use (&$failed) {
            $failed = true;
            throw new RuntimeException('mail server down');
        });
        DB::listen(function (QueryExecuted $q) use (&$failed, &$matched) {
            $matched = $matched || ($failed && str_contains($q->sql, 'expected_payments'));
        });

        $this->post(route('finance.bank-inbox.book', $big), ['category_id' => $this->account($this->a, '6500')->id, 'post' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($big->refresh()->journalEntry->isPosted());
        $this->assertTrue($matched, 'payments are still matched afterwards');
    }

    private function expect(BankImportRow $line, JournalEntry $entry): void
    {
        $commitment = Commitment::query()->create(['entity_id' => $this->a->id, 'type' => 'expense', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->a, '6500')->id, 'amount' => '50', 'currency_code' => 'EUR', 'description' => 'Rent', 'every_months' => 1, 'next_date' => '2026-12-15', 'anchor_date' => '2026-11-15']);
        (new ExpectedPayment)->forceFill(['commitment_id' => $commitment->id, 'due_on' => '2026-11-15', 'amount' => '50', 'currency_code' => 'EUR', 'status' => 'paid', 'bank_import_row_id' => $line->id, 'journal_entry_id' => $entry->id])->save();
    }

    public function test_many_needs_the_right_in_every_company(): void
    {
        $mine = $this->line('-10', 'one');
        $theirs = $this->line('-10', 'two', account: $this->moneyAccount($this->entity('BETA')));
        $row = fn (BankImportRow $r) => ['id' => $r->id, 'category_id' => $this->account($r->moneyAccount->entity, '6400')->id];
        $send = fn (array $rows) => $this->post(route('finance.bank-inbox.book-many'), ['rows' => $rows]);

        $send([$row($mine), ['id' => 999999, 'category_id' => 1]])->assertNotFound();
        $this->actingAs($this->userWithRole(SystemRole::Auditor));
        $send([$row($mine)])->assertForbidden();
        $this->actingAs($this->userWithRole(SystemRole::Manager, $this->a));
        $send([$row($mine), $row($theirs)])->assertForbidden();
        $this->assertSame('pending', $mine->fresh()->status);
        // A category of other books is refused like in the form.
        $send([['id' => $mine->id, 'category_id' => $row($theirs)['category_id']]])->assertInertiaFlash("notBooked.{$mine->id}");
        $send([$row($mine)])->assertInertiaFlash('toast.type', 'success');
    }

    #[DataProvider('sources')]
    public function test_lines_from_elsewhere_do_not_replace_the_remembered_file_format(array $mapping): void
    {
        $csv = ['delimiter' => ';', 'has_header' => true, 'date' => 0, 'date_format' => 'd.m.Y', 'amount' => 1, 'decimal' => ','];
        $this->line('-1', 'x', mapping: $csv);
        $this->line('-2', 'y', mapping: $mapping);

        $this->get(route('finance.bank-inbox.index'))->assertInertia(fn ($p) => $p->where('importAccounts.0.mapping.delimiter', ';')->where('importAccounts.0.mapping.date', 0));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function sources(): array
    {
        return ['assistant' => [['source' => 'mcp']], 'api' => [['source' => 'api', 'integration_id' => 1]], 'nothing' => [[]]];
    }

    public function test_the_assistant_sees_suggestions_and_must_say_refund(): void
    {
        $this->book($this->line('-100', 'Zara'), '6400');
        $back = $this->line('30', 'Zara');
        $finance = $this->userWithRole(SystemRole::Finance, $this->a);
        OnseServer::actingAs($finance)->tool(BankInboxTool::class)->assertSee('"refund":true')->assertSee('1 of 1 earlier lines');

        $book = fn (int $id, array $more) => OnseServer::actingAs($finance)->tool(BookBankLinesTool::class, ['items' => [['row' => $id, 'action' => 'book', 'category' => '6400', ...$more]]]);
        $book($back->id, [])->assertSee('"failed":1');
        $book($this->line('-3', 'Zara')->id, ['refund' => true])->assertSee('"failed":1')->assertSee('money in');
        $book($back->id, ['refund' => true])->assertSee('"ok":1');
        $this->assertSame('booked', $back->fresh()->status);
    }
}
