<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\JournalEntry;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Postgres triggers refuse what the app already refuses — even from code
 * that bypasses App\Ledger\Ledger (raw SQL, a future bug).
 */
class LedgerDatabaseGuardsTest extends LedgerTestCase
{
    private JournalEntry $posted;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Ledger triggers exist on PostgreSQL only.');
        }

        $hold = $this->entity();
        $line = fn (string $code, bool $debit) => new LineInput($this->account($hold, $code), $debit, 'EUR', BigDecimal::of('10'), BigDecimal::one());
        $ledger = app(Ledger::class);
        $this->posted = $ledger->post($ledger->createDraft($hold, CarbonImmutable::parse('2026-01-15'), 'x', JournalType::Manual, [$line('6400', true), $line('3100', false)], null), null);
    }

    public function test_posted_lines_cannot_be_changed(): void
    {
        $this->expectException(QueryException::class);
        DB::table('journal_lines')->where('journal_entry_id', $this->posted->id)->update(['debit' => 11]);
    }

    public function test_posted_lines_cannot_be_added(): void
    {
        $this->expectException(QueryException::class);
        DB::table('journal_lines')->insert([
            'journal_entry_id' => $this->posted->id, 'line_no' => 3, 'gl_account_id' => $this->posted->lines()->first()->gl_account_id,
            'debit' => 1, 'credit' => 0, 'currency_code' => 'EUR', 'amount' => 1, 'rate' => 1,
        ]);
    }

    public function test_posted_entries_cannot_be_edited_or_deleted(): void
    {
        try {
            DB::table('journal_entries')->where('id', $this->posted->id)->update(['description' => 'changed']);
            $this->fail('Update accepted');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(QueryException::class);
        DB::table('journal_entries')->where('id', $this->posted->id)->delete();
    }

    public function test_unbalanced_entries_cannot_be_marked_posted(): void
    {
        $draft = JournalEntry::query()->create(['entity_id' => $this->posted->entity_id, 'date' => '2026-01-16', 'description' => 'raw', 'type' => 'manual']);
        DB::table('journal_lines')->insert([
            ['journal_entry_id' => $draft->id, 'line_no' => 1, 'gl_account_id' => $this->posted->lines()->first()->gl_account_id, 'debit' => 10, 'credit' => 0, 'currency_code' => 'EUR', 'amount' => 10, 'rate' => 1],
            ['journal_entry_id' => $draft->id, 'line_no' => 2, 'gl_account_id' => $this->posted->lines()->get()[1]->gl_account_id, 'debit' => 0, 'credit' => 9, 'currency_code' => 'EUR', 'amount' => 9, 'rate' => 1],
        ]);

        $this->expectException(QueryException::class);
        DB::table('journal_entries')->where('id', $draft->id)->update(['status' => 'posted', 'number' => 'X-1', 'posted_at' => now()]);
    }

    public function test_one_sided_positive_lines_only(): void
    {
        $draft = JournalEntry::query()->create(['entity_id' => $this->posted->entity_id, 'date' => '2026-01-16', 'description' => 'raw', 'type' => 'manual']);

        $this->expectException(QueryException::class);
        DB::table('journal_lines')->insert([
            'journal_entry_id' => $draft->id, 'line_no' => 1, 'gl_account_id' => $this->posted->lines()->first()->gl_account_id,
            'debit' => 5, 'credit' => 5, 'currency_code' => 'EUR', 'amount' => 5, 'rate' => 1,
        ]);
    }
}
