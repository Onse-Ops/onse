<?php

namespace Tests\Feature\Mcp;

use App\Banking\BankInbox;
use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\BankInboxTool;
use App\Mcp\Tools\BookBankLinesTool;
use App\Mcp\Tools\ManageTransactionsTool;
use App\Models\BankImportRow;
use App\Models\Counterparty;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

class McpBankInboxToolsTest extends LedgerTestCase
{
    /** @param list<array{0: string, 1: string, 2: string}> $lines date, amount, reference */
    private function import(MoneyAccount $account, array $lines): void
    {
        app(BankInbox::class)->importLines($account, array_map(fn ($l) => ['date' => $l[0], 'amount' => $l[1], 'description' => "Line {$l[2]}", 'reference' => $l[2], 'counterparty' => null], $lines), 'statement.pdf', [], $this->owner());
    }

    private function row(string $reference, string $status = 'pending'): BankImportRow
    {
        return BankImportRow::query()->where('reference', $reference)->where('status', $status)->firstOrFail();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $extra
     */
    private function book(User $user, array $items, array $extra = []): TestResponse
    {
        return OnseServer::actingAs($user)->tool(BookBankLinesTool::class, [...$extra, 'items' => $items]);
    }

    public function test_lists_waiting_lines_with_the_duplicate_flag_in_visible_entities_only(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $bank = $this->moneyAccount($a, name: 'Revolut EUR');
        $this->import($bank, [['2026-11-15', '-120.50', 'R1']]);
        $this->import($bank, [['2026-11-15', '-120.50', 'R1']]); // the same statement again
        $this->import($this->moneyAccount($b, name: 'Beta bank'), [['2026-11-15', '99', 'SECRET']]);

        OnseServer::actingAs($this->userWithRole(SystemRole::Finance, $a))->tool(BankInboxTool::class)
            ->assertSee('"reference":"R1"')->assertSee('"status":"duplicate"')->assertSee('"possible_duplicate":true')
            ->assertSee('"amount":"-120.5"')->assertSee('Revolut EUR')->assertDontSee('SECRET');
        OnseServer::actingAs($this->userWithRole(SystemRole::Employee))->tool(BankInboxTool::class)->assertDontSee('R1');
    }

    public function test_books_expenses_income_and_transfers(): void
    {
        $a = $this->entity('ALPHA');
        $bank = $this->moneyAccount($a, name: 'Revolut EUR');
        $savings = $this->moneyAccount($a, name: 'Savings');
        $this->import($bank, [['2026-11-15', '-120.50', 'R1'], ['2026-11-16', '3000', 'R2'], ['2026-11-17', '-500', 'R3']]);
        $finance = $this->userWithRole(SystemRole::Finance, $a);

        $this->book($finance, [
            ['row' => $this->row('R1')->id, 'action' => 'book', 'category' => '6400', 'counterparty' => 'Figma'],
            ['row' => $this->row('R2')->id, 'action' => 'book', 'category' => '6400'], // an expense category for money in
            ['row' => $this->row('R3')->id, 'action' => 'book', 'kind' => 'transfer', 'other_account' => 'Savings'],
        ], ['post' => true, 'create_missing_counterparties' => true])->assertSee('"ok":2')->assertSee('"failed":1')->assertSee('income category');

        $rent = $this->row('R1', 'booked')->journalEntry;
        $this->assertTrue($rent?->isPosted());
        $this->assertSame('expense', $rent?->type->value);
        $this->assertNotNull(Counterparty::query()->where('name', 'Figma')->first());
        $transfer = $this->row('R3', 'booked')->journalEntry;
        $this->assertSame('transfer', $transfer?->type->value);
        $this->assertTrue($transfer?->lines()->where('gl_account_id', $savings->gl_account_id)->exists());

        // Drafts unless post is true.
        $this->book($finance, [['row' => $this->row('R2')->id, 'action' => 'book', 'category' => '4200']])->assertSee('"status":"draft"');
    }

    public function test_link_ignore_reopen_and_duplicates(): void
    {
        $a = $this->entity('ALPHA');
        $bank = $this->moneyAccount($a);
        $this->import($bank, [['2026-11-15', '-120.50', 'R1'], ['2026-11-16', '3000', 'R2']]);
        $this->import($bank, [['2026-11-15', '-120.50', 'R1']]);
        $finance = $this->userWithRole(SystemRole::Finance, $a);
        $duplicate = $this->row('R1', 'duplicate');

        // A possible duplicate needs confirming.
        $this->book($finance, [['row' => $duplicate->id, 'action' => 'book', 'category' => '6400']])->assertSee('confirm_duplicate');
        $this->book($finance, [['row' => $duplicate->id, 'action' => 'book', 'category' => '6400', 'confirm_duplicate' => true]], ['post' => true])->assertSee('"ok":1');
        $entry = $duplicate->fresh()?->journalEntry;
        $this->assertNotNull($entry);

        // The original line is matched to that entry instead of booking it twice: only one line per entry.
        $original = $this->row('R1');
        $this->book($finance, [['row' => $original->id, 'action' => 'link', 'entry' => $entry->id]])->assertSee('already matched');
        $this->book($finance, [['row' => $original->id, 'action' => 'ignore']])->assertSee('"status":"ignored"');
        $this->book($finance, [['row' => $original->id, 'action' => 'reopen']])->assertSee('"status":"pending"');

        // Posted: reverse it first, then reopen; then the line can be linked to another entry.
        $this->book($finance, [['row' => $duplicate->id, 'action' => 'reopen']])->assertSee('Reverse it first');
        OnseServer::actingAs($finance)->tool(ManageTransactionsTool::class, ['items' => [['entry' => $entry->id, 'action' => 'reverse', 'date' => '2026-11-20']]])->assertSee('"ok":1');
        $this->book($finance, [['row' => $duplicate->id, 'action' => 'reopen']])->assertSee('"status":"duplicate"');
        $this->book($finance, [['row' => $original->id, 'action' => 'link', 'entry' => $entry->id]])->assertSee('not reversed');

        // A draft created from the inbox is deleted on reopen; manage-transactions refuses to delete it.
        $this->book($finance, [['row' => $this->row('R2')->id, 'action' => 'book', 'category' => '4200']]);
        $draft = $this->row('R2', 'booked')->journalEntry;
        OnseServer::actingAs($finance)->tool(ManageTransactionsTool::class, ['items' => [['entry' => $draft?->id, 'action' => 'delete']]])->assertSee('bank inbox');
        $this->book($finance, [['row' => $this->row('R2', 'booked')->id, 'action' => 'reopen']])->assertSee('"status":"pending"');
        $this->assertNull(JournalEntry::query()->find($draft?->id));
    }

    public function test_needs_finance_post_in_the_accounts_entity(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $this->import($this->moneyAccount($a), [['2026-11-15', '-120.50', 'R1']]);
        $row = $this->row('R1');

        $this->book($this->userWithRole(SystemRole::Manager, $b), [['row' => $row->id, 'action' => 'ignore'], ['row' => $row->id, 'action' => 'book', 'category' => '6400']])
            ->assertSee('"failed":2')->assertSee('You do not have access');
        $this->book($this->userWithRole(SystemRole::Auditor, $a), [['row' => $row->id, 'action' => 'ignore']])->assertSee('You do not have access');
        $this->book($this->owner(), [['row' => 999999, 'action' => 'ignore']])->assertSee('You do not have access');
        $this->assertSame('pending', $row->fresh()?->status);
    }
}
