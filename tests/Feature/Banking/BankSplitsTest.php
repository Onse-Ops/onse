<?php

namespace Tests\Feature\Banking;

use App\Banking\BankInbox;
use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\BookBankLinesTool;
use App\Models\BankImportRow;
use App\Models\Entity;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use Brick\Math\BigDecimal;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

class BankSplitsTest extends LedgerTestCase
{
    private Entity $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->entity('ALPHA');
        $this->actingAs($this->owner());
    }

    private function line(string $amount, ?MoneyAccount $account = null): BankImportRow
    {
        static $n = 0;

        return app(BankInbox::class)->importLines($account ?? $this->moneyAccount($this->a, name: 'B'.++$n), [['date' => '2026-01-15', 'amount' => $amount, 'description' => 'Supermarket', 'reference' => 'S'.++$n, 'counterparty' => null]], 's', [], auth()->user())->rows()->sole();
    }

    /** @param list<array{string, string}> $parts code, amount */
    private function split(BankImportRow $row, array $parts): TestResponse
    {
        return $this->post(route('finance.bank-inbox.book', $row), ['post' => true, 'splits' => array_map(fn (array $p) => ['category_id' => $this->account($this->a, $p[0])->id, 'amount' => $p[1]], $parts)]);
    }

    /** @return list<array{string, string, string}> code, debit, credit */
    private function lines(BankImportRow $row): array
    {
        return $row->refresh()->journalEntry->lines()->with('account')->orderBy('line_no')->get()
            ->map(fn (JournalLine $l) => [$l->account->code, (string) BigDecimal::of($l->debit)->strippedOfTrailingZeros(), (string) BigDecimal::of($l->credit)->strippedOfTrailingZeros()])->all();
    }

    public function test_a_line_goes_to_several_categories(): void
    {
        $row = $this->line('-80.50');
        $this->split($row, [['6400', '60'], ['6500', '20,5']])->assertSessionHasNoErrors();

        $entry = $row->refresh()->journalEntry;
        $this->assertTrue($entry->isPosted());
        $this->assertSame([['6400', '60', '0'], ['6500', '20.5', '0'], [$row->moneyAccount->glAccount->code, '0', '80.5']], $this->lines($row));
        $this->assertNull($entry->meta['category_id']);
        $this->assertCount(2, $entry->meta['splits']);
    }

    public function test_money_in_can_be_income_and_a_refund_at_once(): void
    {
        $row = $this->line('100');
        $this->split($row, [['4100', '70'], ['6400', '30']])->assertSessionHasNoErrors();
        $this->assertSame([['4100', '0', '70'], ['6400', '0', '30'], [$row->moneyAccount->glAccount->code, '100', '0']], $this->lines($row));
    }

    public function test_rounding_in_the_books_currency_still_balances(): void
    {
        $this->rate('USD', '0.333333', '2026-01-15');
        $row = $this->line('-1.00', $this->moneyAccount($this->a, 'USD', name: 'USD'));
        // 0.34 → 0.11, twice 0.33 → 0.11, together 0.33; and five small ones that don't.
        $this->split($row, [['6400', '0.34'], ['6500', '0.33'], ['6700', '0.33']])->assertSessionHasNoErrors();
        $this->assertTrue($row->refresh()->journalEntry->isPosted());

        $row = $this->line('-1.00', $row->moneyAccount);
        $this->split($row, [['6400', '0.05'], ['6500', '0.05'], ['6400', '0.05'], ['6500', '0.05'], ['6700', '0.80']])->assertSessionHasNoErrors();
        $lines = $this->lines($row);
        // 4 × 0.02 + 0.27 = 0.35 would be more than the 0.33 that left the account.
        $this->assertSame(['0.02', '0.02', '0.02', '0.02', '0.25'], array_slice(array_column($lines, 1), 0, 5));
        $this->assertSame('0.33', $lines[5][2]);
    }

    public function test_parts_that_do_not_fit_are_refused(): void
    {
        $row = $this->line('-100');
        $this->split($row, [['6400', '60'], ['6500', '30']])->assertSessionHasErrors('splits');
        $this->split($row, [['6400', '60'], ['6500', '50']])->assertSessionHasErrors('splits');
        $this->split($row, [['6400', '100']])->assertSessionHasErrors('splits');
        $this->split($row, [['6400', '150'], ['6500', '-50']])->assertSessionHasErrors('splits.1.amount');
        $this->split($row, [['6400', '99.999'], ['6500', '0.001']])->assertSessionHasErrors('splits.0.amount');
        $this->split($row, [['6400', '50'], ['4100', '50']])->assertSessionHasErrors('splits.1.category_id');
        $other = $this->account($this->entity('BETA'), '6400')->id;
        $this->post(route('finance.bank-inbox.book', $row), ['splits' => [['category_id' => $other, 'amount' => '50'], ['category_id' => $other, 'amount' => '50']]])->assertSessionHasErrors('splits.0.category_id');
        $this->post(route('finance.bank-inbox.book', $row), [])->assertSessionHasErrors('category_id');
        $this->assertSame('pending', $row->refresh()->status);
    }

    public function test_the_approval_limit_looks_at_the_whole_line(): void
    {
        $this->a->update(['expense_approval_threshold' => '1000']);
        $this->actingAs($this->userWithRole(SystemRole::Manager, $this->a));
        $row = $this->line('-1500');
        $this->split($row, [['6400', '900'], ['6500', '600']])->assertSessionHasNoErrors();
        $this->assertFalse($row->refresh()->journalEntry->isPosted());
    }

    public function test_the_assistant_splits_too(): void
    {
        $row = $this->line('-100');
        $book = fn (array $splits) => OnseServer::actingAs($this->userWithRole(SystemRole::Finance, $this->a))->tool(BookBankLinesTool::class, ['post' => true, 'items' => [['row' => $row->id, 'action' => 'book', 'splits' => $splits]]]);

        $book([['category' => '6400', 'amount' => '60'], ['category' => '6500', 'amount' => '50']])->assertSee('"failed":1')->assertSee('add up');
        $book([['category' => '6400', 'amount' => '60'], ['category' => '6500', 'amount' => '40']])->assertSee('"ok":1');
        $this->assertCount(3, $this->lines($row));
    }
}
