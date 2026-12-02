<?php

namespace Tests\Feature\Mcp;

use App\Enums\SystemRole;
use App\Ledger\Ledger;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\FindCounterpartiesTool;
use App\Mcp\Tools\ListTransactionsTool;
use App\Mcp\Tools\RecordExpenseTool;
use App\Mcp\Tools\RecordTransactionsTool;
use App\Models\JournalEntry;
use Tests\Feature\Finance\LedgerTestCase;

class McpBookkeepingTest extends LedgerTestCase
{
    public function test_sending_the_same_spreadsheet_twice_books_it_once(): void
    {
        $a = $this->entity('ALPHA');
        $this->moneyAccount($a, name: 'Revolut EUR');
        $finance = $this->userWithRole(SystemRole::Finance);
        $items = [
            ['type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-03', 'description' => 'Figma', 'amount' => '45.00', 'account' => 'Revolut EUR', 'category' => '6400', 'counterparty' => 'Figma'],
            ['type' => 'income', 'entity' => 'ALPHA', 'date' => '2026-11-05', 'description' => 'Client', 'amount' => '1000', 'account' => 'Revolut EUR', 'category' => '4200'],
        ];

        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => $items, 'create_missing_counterparties' => true])->assertSee('"ok":2');
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => $items, 'create_missing_counterparties' => true])
            ->assertSee('"failed":2')->assertSee('already this payment');
        $this->assertSame(2, JournalEntry::query()->count());

        // A real second payment of the same amount that day.
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => [[...$items[0], 'allow_duplicate' => true]]])->assertSee('"ok":1');
        $this->assertSame(3, JournalEntry::query()->count());

        // Money in and money out of the same amount are different payments.
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => [[...$items[1], 'type' => 'expense', 'category' => '6400']]])->assertSee('"ok":1');
    }

    public function test_single_expense_is_guarded_and_counterparties_show_how_they_were_booked(): void
    {
        $a = $this->entity('ALPHA');
        $card = $this->moneyAccount($a, name: 'Wise card');
        $finance = $this->userWithRole(SystemRole::Finance);
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['items' => [
            ['type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-03', 'description' => 'Servers', 'amount' => '40', 'account' => 'Wise card', 'category' => '6400', 'counterparty' => 'Hetzner'],
        ], 'create_missing_counterparties' => true])->assertSee('"ok":1');

        OnseServer::actingAs($finance)->tool(FindCounterpartiesTool::class, ['search' => 'hetz'])
            ->assertSee('"usually_booked"')->assertSee('"category":"6400"')->assertSee('"entity":"ALPHA"')->assertSee('Wise card');

        OnseServer::actingAs($finance)->tool(RecordExpenseTool::class, [
            'entity' => 'ALPHA', 'money_account_id' => $card->id, 'category' => '6400', 'amount' => '40', 'date' => '2026-11-03', 'description' => 'Servers again',
        ])->assertSee('already this payment');
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_listing_leaves_out_reversed_mistakes_unless_asked(): void
    {
        $a = $this->entity('ALPHA');
        $this->moneyAccount($a, name: 'Revolut EUR');
        $finance = $this->userWithRole(SystemRole::Finance);
        OnseServer::actingAs($finance)->tool(RecordTransactionsTool::class, ['post' => true, 'items' => [
            ['type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-03', 'description' => 'Mistake', 'amount' => '45', 'account' => 'Revolut EUR', 'category' => '6400'],
            ['type' => 'expense', 'entity' => 'ALPHA', 'date' => '2026-11-04', 'description' => 'Servers', 'amount' => '40', 'account' => 'Revolut EUR', 'category' => '6400'],
        ]])->assertSee('"ok":2');
        app(Ledger::class)->reverse(JournalEntry::query()->where('description', 'Mistake')->sole(), null, $finance);

        OnseServer::actingAs($finance)->tool(ListTransactionsTool::class)->assertSee('Servers')->assertDontSee('Mistake');
        OnseServer::actingAs($finance)->tool(ListTransactionsTool::class, ['include_reversed' => true])->assertSee('Mistake');
    }
}
