<?php

namespace Tests\Feature\Finance;

use App\Audit\ActivityRecord;
use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Operations\RecordCashflow;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\ManageTransactionsTool;
use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\JournalEntryDescriptionChange;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A posted entry's description can be corrected, nothing else of it, and
 * every former description stays in its history.
 */
class EntryDescriptionTest extends LedgerTestCase
{
    private function posted(User $user, string $description = 'USDT in'): JournalEntry
    {
        $hold = $this->entity();

        return app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $this->moneyAccount($hold)->id,
            'category_id' => $this->account($hold, '4200')->id, 'amount' => '100', 'description' => $description,
        ], $user, post: true);
    }

    public function test_the_description_changes_with_its_history_and_nothing_else(): void
    {
        $owner = $this->owner();
        $entry = $this->posted($owner);
        $lines = $entry->lines()->orderBy('id')->get(['debit', 'credit', 'amount', 'gl_account_id'])->toArray();

        app(Ledger::class)->changeDescription($entry, '  Client payment for January  ', $owner);
        app(Ledger::class)->changeDescription($entry, 'Client payment, January', $owner);

        $entry->refresh();
        $this->assertSame('Client payment, January', $entry->description);
        $this->assertTrue($entry->isPosted());
        $this->assertSame($lines, $entry->lines()->orderBy('id')->get(['debit', 'credit', 'amount', 'gl_account_id'])->toArray());
        // Lines that repeated the entry's text follow it.
        $this->assertSame(['Client payment, January'], $entry->lines()->pluck('description')->unique()->values()->all());

        $history = $entry->descriptionChanges()->orderBy('id')->get();
        $this->assertSame([['USDT in', 'Client payment for January'], ['Client payment for January', 'Client payment, January']],
            $history->map(fn ($c) => [$c->old_description, $c->new_description])->all());
        $this->assertSame($owner->id, $history->first()->changed_by);
        $this->assertSame(2, ActivityRecord::query()->where('event', 'journal_description_changed')->count());

        $this->expectException(LogicException::class);
        $history->first()->delete();
    }

    public function test_drafts_blank_and_unchanged_descriptions(): void
    {
        $owner = $this->owner();
        $entry = $this->posted($owner);
        $ledger = app(Ledger::class);

        $ledger->changeDescription($entry, 'USDT in', $owner);
        $this->assertSame(0, JournalEntryDescriptionChange::query()->count());

        try {
            $ledger->changeDescription($entry, '   ', $owner);
            $this->fail('Blank description accepted');
        } catch (LedgerException $e) {
            $this->assertSame('description', $e->field);
        }

        $draft = $ledger->createDraft($entry->entity, CarbonImmutable::parse('2026-01-16'), 'draft', JournalType::Manual, [
            new LineInput($this->account($entry->entity, '6400'), true, 'EUR', BigDecimal::of('10'), BigDecimal::one()),
            new LineInput($this->account($entry->entity, '3100'), false, 'EUR', BigDecimal::of('10'), BigDecimal::one()),
        ], $owner);
        $this->expectException(LedgerException::class);
        $ledger->changeDescription($draft, 'other', $owner);
    }

    public function test_a_closed_month_keeps_its_descriptions(): void
    {
        $owner = $this->owner();
        $entry = $this->posted($owner);
        AccountingPeriod::query()->create(['entity_id' => $entry->entity_id, 'month' => '2026-01-01'])->forceFill(['locked_at' => now()])->save();

        try {
            app(Ledger::class)->changeDescription($entry, 'Client payment', $owner);
            $this->fail('Changed a description in a closed month');
        } catch (LedgerException $e) {
            $this->assertSame('description', $e->field);
        }
        $this->assertSame('USDT in', $entry->fresh()->description);
        $this->assertSame(0, JournalEntryDescriptionChange::query()->count());
    }

    public function test_http_endpoint_permissions_and_page(): void
    {
        $owner = $this->owner();
        $entry = $this->posted($owner);

        $this->actingAs($this->userWithRole(SystemRole::Auditor))
            ->put(route('finance.transactions.description', $entry), ['description' => 'x'])->assertForbidden();

        $this->actingAs($owner)->put(route('finance.transactions.description', $entry), ['description' => ''])->assertSessionHasErrors('description');
        $this->actingAs($owner)->put(route('finance.transactions.description', $entry), ['description' => 'Client payment'])->assertSessionHasNoErrors();

        $this->actingAs($owner)->get(route('finance.transactions.show', $entry))->assertInertia(fn ($p) => $p
            ->where('entry.description', 'Client payment')
            ->where('entry.descriptionHistory.0.old', 'USDT in')
            ->where('entry.descriptionHistory.0.new', 'Client payment')
            ->where('can.describe', true));
    }

    public function test_mcp_describe_action(): void
    {
        $owner = $this->owner();
        $entry = $this->posted($owner);

        OnseServer::actingAs($owner)->tool(ManageTransactionsTool::class, ['items' => [['entry' => $entry->id, 'action' => 'describe', 'description' => 'Client payment']]])->assertSee('"ok":1');

        $this->assertSame('Client payment', $entry->fresh()->description);
        $this->assertSame(1, $entry->descriptionChanges()->count());
    }

    public function test_postgres_lets_a_posted_entry_change_only_its_description_and_only_with_history(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Ledger triggers exist on PostgreSQL only.');
        }
        $owner = $this->owner();
        $entry = $this->posted($owner);

        // Without a history row: refused.
        $this->assertRefused(fn () => DB::table('journal_entries')->where('id', $entry->id)->update(['description' => 'quiet']));
        $this->assertRefused(fn () => DB::table('journal_lines')->where('journal_entry_id', $entry->id)->update(['description' => 'quiet']));

        // With one, still only the description.
        $this->assertRefused(fn () => DB::transaction(function () use ($entry) {
            DB::table('journal_entry_description_changes')->insert(['journal_entry_id' => $entry->id, 'old_description' => 'USDT in', 'new_description' => 'x', 'created_at' => now()]);
            DB::table('journal_entries')->where('id', $entry->id)->update(['description' => 'x', 'date' => '2026-01-20']);
        }));
        $this->assertRefused(fn () => DB::transaction(function () use ($entry) {
            DB::table('journal_entry_description_changes')->insert(['journal_entry_id' => $entry->id, 'old_description' => 'USDT in', 'new_description' => 'x', 'created_at' => now()]);
            DB::table('journal_lines')->where('journal_entry_id', $entry->id)->update(['debit' => 1]);
        }));

        app(Ledger::class)->changeDescription($entry, 'Client payment', $owner);
        $this->assertSame('Client payment', $entry->fresh()->description);

        $this->assertRefused(fn () => DB::table('journal_entry_description_changes')->delete());
    }

    private function assertRefused(callable $write): void
    {
        try {
            DB::transaction(fn () => $write());
            $this->fail('Write accepted');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
