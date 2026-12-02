<?php

namespace Tests\Feature\Finance;

use App\Audit\AuditTagger;
use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\ManageTransactionsTool;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

class ReversalsPageTest extends LedgerTestCase
{
    private function expense(Entity $entity, MoneyAccount $bank, string $description, string $date = '2026-01-15'): JournalEntry
    {
        $this->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $entity->id, 'date' => $date, 'money_account_id' => $bank->id,
            'category_id' => $this->account($entity, '6400')->id, 'amount' => '25.50', 'description' => $description, 'post' => true,
        ])->assertSessionHasNoErrors();

        return JournalEntry::query()->where('description', $description)->sole();
    }

    public function test_reversals_show_what_was_cancelled_by_whom_and_why(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $finance = $this->userWithRole(SystemRole::Finance);
        $this->actingAs($finance);
        $twice = $this->expense($hold, $bank, 'Notion');
        $wrong = $this->expense($hold, $bank, 'Figma', '2026-01-16');
        $this->expense($hold, $bank, 'Kept', '2026-01-17');

        // The web form asks why.
        $this->post(route('finance.transactions.reverse', $twice), ['date' => '2026-01-20'])->assertSessionHasErrors('reason');
        $this->post(route('finance.transactions.reverse', $twice), ['date' => '2026-01-20', 'reason' => 'Booked twice'])->assertSessionHasNoErrors();
        // What the MCP route's audit:mcp middleware sets on a real request.
        Context::addHidden(AuditTagger::CONTEXT_VIA, 'mcp');
        OnseServer::actingAs($finance)->tool(ManageTransactionsTool::class, ['items' => [['entry' => $wrong->id, 'action' => 'reverse', 'date' => '2026-01-21', 'reason' => 'Wrong card']]])->assertSee('"ok":1');

        $this->actingAs($finance)->get(route('finance.reversals.index'))->assertOk()->assertInertia(fn ($p) => $p
            ->component('finance/reversals')
            ->has('entries.data', 2)
            ->where('entries.data.0.original.description', 'Figma')
            ->where('entries.data.0.reason', 'Wrong card')
            ->where('entries.data.0.via', 'mcp')
            ->where('entries.data.1.original.description', 'Notion')
            ->where('entries.data.1.original.id', $twice->id)
            ->where('entries.data.1.reason', 'Booked twice')
            ->where('entries.data.1.reversedBy', $finance->name)
            ->where('entries.data.1.via', 'web')
            ->where('entries.data.1.total', '25.5'));

        $this->get(route('finance.reversals.index', ['search' => 'twice']))->assertInertia(fn ($p) => $p->has('entries.data', 1));
        $this->get(route('finance.reversals.index', ['search' => 'figma']))->assertInertia(fn ($p) => $p->has('entries.data', 1));
        $this->get(route('finance.reversals.index', ['from' => '2026-01-21']))->assertInertia(fn ($p) => $p->has('entries.data', 1));
    }

    public function test_older_reversals_keep_the_reason_from_their_description_and_access_is_scoped(): void
    {
        $hold = $this->entity();
        $other = $this->entity('OTHER');
        $this->actingAs($this->owner());
        $entry = $this->expense($hold, $this->moneyAccount($hold), 'Notion');
        $this->expense($other, $this->moneyAccount($other), 'Elsewhere');
        $this->post(route('finance.transactions.reverse', $entry), ['reason' => 'Booked twice']);
        // As written before the reason had its own field (Postgres refuses edits of posted entries).
        if (DB::getDriverName() !== 'pgsql') {
            JournalEntry::query()->where('reversal_of_id', $entry->id)->update(['meta' => null]);
        }

        $this->get(route('finance.reversals.index'))->assertInertia(fn ($p) => $p->where('entries.data.0.reason', 'Booked twice'));

        $this->actingAs($this->userWithRole(SystemRole::Finance, $other))->get(route('finance.reversals.index'))
            ->assertInertia(fn ($p) => $p->has('entries.data', 0));
        $this->actingAs($this->userWithRole(SystemRole::Hr))->get(route('finance.reversals.index'))->assertForbidden();
    }
}
