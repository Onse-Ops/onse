<?php

namespace Tests\Feature\Mcp;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordIntercompanyTransfer;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\ManageTransactionsTool;
use App\Models\AccountingPeriod;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use Laravel\Mcp\Server\Testing\TestResponse;
use Tests\Feature\Finance\LedgerTestCase;

class McpManageTransactionsTest extends LedgerTestCase
{
    private function expense(Entity $entity, MoneyAccount $bank, User $by, string $amount = '45.00', string $date = '2026-11-03'): JournalEntry
    {
        return app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $entity->id, 'date' => $date, 'money_account_id' => $bank->id,
            'category_id' => $this->account($entity, '6400')->id, 'amount' => $amount, 'description' => 'Figma',
        ], $by, false);
    }

    /** @param list<array<string, mixed>> $items */
    private function manage(User $user, array $items): TestResponse
    {
        return OnseServer::actingAs($user)->tool(ManageTransactionsTool::class, ['items' => $items]);
    }

    public function test_post_reverse_and_delete(): void
    {
        $a = $this->entity('ALPHA');
        $bank = $this->moneyAccount($a);
        $finance = $this->userWithRole(SystemRole::Finance, $a);
        $draft = $this->expense($a, $bank, $finance);
        $other = $this->expense($a, $bank, $finance);

        $this->manage($finance, [['entry' => $draft->id, 'action' => 'post'], ['entry' => $other->id, 'action' => 'delete']])
            ->assertSee('"ok":2')->assertSee('"status":"posted"');
        $this->assertTrue($draft->fresh()->isPosted());
        $this->assertNull(JournalEntry::query()->find($other->id));

        // Not before the entry, then on a valid date.
        $this->manage($finance, [['entry' => $draft->id, 'action' => 'reverse', 'date' => '2026-11-01']])->assertSee('"failed":1')->assertSee('date:');
        $this->manage($finance, [['entry' => $draft->id, 'action' => 'reverse', 'date' => '2026-11-10', 'reason' => 'duplicate']])->assertSee('"ok":1');
        $reversal = JournalEntry::query()->where('reversal_of_id', $draft->id)->sole();
        $this->assertTrue($reversal->isPosted());
        $this->assertSame('2026-11-10', $reversal->date->toDateString());
        $this->assertStringContainsString('duplicate', $reversal->description);

        // Posted entries are never deleted; a reversal is not reversed again.
        $this->manage($finance, [['entry' => $draft->id, 'action' => 'delete'], ['entry' => $draft->id, 'action' => 'reverse']])->assertSee('"failed":2');
        $this->assertTrue($draft->fresh()->isPosted());
    }

    public function test_needs_finance_post_in_the_entity(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $draft = $this->expense($a, $this->moneyAccount($a), $this->owner());

        $this->manage($this->userWithRole(SystemRole::Manager, $b), [['entry' => $draft->id, 'action' => 'post'], ['entry' => $draft->id, 'action' => 'delete']])
            ->assertSee('"failed":2')->assertSee('You do not have access');
        $this->manage($this->userWithRole(SystemRole::Auditor, $a), [['entry' => $draft->id, 'action' => 'post']])->assertSee('You do not have access');
        // Unknown ids give the same answer (no probing).
        $this->manage($this->owner(), [['entry' => 999999, 'action' => 'post']])->assertSee('You do not have access');
        $this->assertFalse($draft->fresh()->isPosted());
    }

    public function test_payroll_entries_are_refused(): void
    {
        $a = $this->entity('ALPHA');
        $draft = $this->expense($a, $this->moneyAccount($a), $this->owner());
        $draft->forceFill(['meta' => [...($draft->meta ?? []), 'source' => 'payroll']])->save();

        $this->manage($this->owner(), [['entry' => $draft->id, 'action' => 'post'], ['entry' => $draft->id, 'action' => 'delete']])
            ->assertSee('"failed":2')->assertSee('payroll run');
        $this->assertNotNull(JournalEntry::query()->find($draft->id));
        $this->assertFalse($draft->fresh()->isPosted());
    }

    public function test_intercompany_pairs_move_together(): void
    {
        $hold = $this->entity('HOLD');
        $ops = $this->entity('OPS');
        $from = $this->moneyAccount($hold);
        $to = $this->moneyAccount($ops);
        [$a, $b] = app(RecordIntercompanyTransfer::class)->handle([
            'from_entity_id' => $hold->id, 'to_entity_id' => $ops->id, 'date' => '2026-11-03',
            'from_account_id' => $from->id, 'to_account_id' => $to->id,
            'amount_from' => '1000', 'amount_to' => '1000', 'description' => 'Funding',
        ], $this->owner(), post: false);

        // finance.post in only one side is not enough.
        $this->manage($this->userWithRole(SystemRole::Finance, $hold), [['entry' => $a->id, 'action' => 'post']])->assertSee('You do not have access');
        $this->assertFalse($b->fresh()->isPosted());

        $finance = $this->userWithRole(SystemRole::Finance);
        $this->manage($finance, [['entry' => $b->id, 'action' => 'post']])->assertSee('"ok":1');
        $this->assertTrue($a->fresh()->isPosted() && $b->fresh()->isPosted());

        $this->manage($finance, [['entry' => $a->id, 'action' => 'reverse']])->assertSee('"ok":1')->assertSee('sibling');
        $reversals = JournalEntry::query()->whereIn('reversal_of_id', [$a->id, $b->id])->get();
        $this->assertCount(2, $reversals);
        $this->assertNotNull($reversals[0]->group_uuid);
        $this->assertSame($reversals[0]->group_uuid, $reversals[1]->group_uuid);

        // Deleting a draft pair deletes both.
        [$c, $d] = app(RecordIntercompanyTransfer::class)->handle([
            'from_entity_id' => $hold->id, 'to_entity_id' => $ops->id, 'date' => '2026-11-04',
            'from_account_id' => $from->id, 'to_account_id' => $to->id,
            'amount_from' => '10', 'amount_to' => '10', 'description' => 'Top-up',
        ], $this->owner(), post: false);
        $this->manage($finance, [['entry' => $c->id, 'action' => 'delete']])->assertSee('"deleted":['.$c->id.','.$d->id.']');
        $this->assertSame(0, JournalEntry::query()->whereKey([$c->id, $d->id])->count());
    }

    public function test_locked_periods_and_the_approval_rule_apply(): void
    {
        $a = $this->entity('ALPHA');
        $bank = $this->moneyAccount($a);
        $finance = $this->userWithRole(SystemRole::Finance, $a);

        $october = $this->expense($a, $bank, $finance, date: '2026-10-15');
        AccountingPeriod::query()->create(['entity_id' => $a->id, 'month' => '2026-10-01'])->forceFill(['locked_at' => now()])->save();
        $this->manage($finance, [['entry' => $october->id, 'action' => 'post']])->assertSee('is closed');
        $this->assertFalse($october->fresh()->isPosted());

        $a->update(['expense_approval_threshold' => '100']);
        $big = $this->expense($a, $bank, $finance, '500');
        $this->manage($finance, [['entry' => $big->id, 'action' => 'post']])->assertSee('approval limit');
        $this->assertFalse($big->fresh()->isPosted());
        // A second person with approval rights may post it.
        $this->manage($this->userWithRole(SystemRole::Finance, $a), [['entry' => $big->id, 'action' => 'post']])->assertSee('"ok":1');
        $this->assertTrue($big->fresh()->isPosted());
    }

    public function test_dry_run_changes_nothing(): void
    {
        $a = $this->entity('ALPHA');
        $draft = $this->expense($a, $this->moneyAccount($a), $this->owner());

        OnseServer::actingAs($this->owner())->tool(ManageTransactionsTool::class, ['dry_run' => true, 'items' => [['entry' => $draft->id, 'action' => 'post']]])
            ->assertSee('"dry_run":true')->assertSee('"ok":1');
        $this->assertFalse($draft->fresh()->isPosted());
    }
}
