<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Models\AccountingPeriod;
use App\Models\Entity;
use App\Models\JournalEntry;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

class LedgerEngineTest extends LedgerTestCase
{
    private function line(string $code, bool $debit, string $amount, ?Entity $entity = null, string $currency = 'EUR', string $rate = '1'): LineInput
    {
        return new LineInput($this->account($entity ?? $this->hold, $code), $debit, $currency, BigDecimal::of($amount), BigDecimal::of($rate));
    }

    private Entity $hold;

    private Ledger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hold = $this->entity();
        $this->ledger = app(Ledger::class);
    }

    private function draft(array $lines, string $date = '2026-01-15'): JournalEntry
    {
        return $this->ledger->createDraft($this->hold, CarbonImmutable::parse($date), 'Test', JournalType::Manual, $lines, null);
    }

    public function test_every_new_entity_gets_the_default_chart(): void
    {
        $this->assertSame(count(config('chart_of_accounts')), $this->hold->glAccounts()->count());
        $this->assertSame('fx_gain_loss', $this->account($this->hold, '7100')->system_key);
    }

    public function test_posting_assigns_sequential_numbers_per_entity_and_year(): void
    {
        $a = $this->ledger->post($this->draft([$this->line('6400', true, '10'), $this->line('3100', false, '10')]), null);
        $b = $this->ledger->post($this->draft([$this->line('6400', true, '5'), $this->line('3100', false, '5')]), null);
        $c = $this->ledger->post($this->draft([$this->line('6400', true, '5'), $this->line('3100', false, '5')], '2027-02-01'), null);

        $this->assertSame('HOLD-2026-000001', $a->number);
        $this->assertSame('HOLD-2026-000002', $b->number);
        $this->assertSame('HOLD-2027-000001', $c->number);
        $this->assertSame(JournalStatus::Posted, $a->status);
        $this->assertDatabaseHas('activity_log', ['event' => 'journal_posted', 'subject_id' => $a->id]);
    }

    public function test_unbalanced_entries_cannot_be_posted(): void
    {
        $draft = $this->draft([$this->line('6400', true, '10'), $this->line('3100', false, '9.99')]);

        $this->expectException(LedgerException::class);
        $this->ledger->post($draft, null);
    }

    public function test_lines_are_validated(): void
    {
        $other = $this->entity('OTHER');

        foreach ([
            'other entity' => fn () => $this->draft([$this->line('6400', true, '1'), $this->line('3100', false, '1', $other)]),
            'header account' => fn () => $this->draft([$this->line('6000', true, '1'), $this->line('3100', false, '1')]),
            'one line' => fn () => $this->draft([$this->line('6400', true, '1')]),
            'zero amount' => fn () => $this->draft([$this->line('6400', true, '0'), $this->line('3100', false, '0')]),
            'too small for EUR' => fn () => $this->draft([$this->line('6400', true, '0.001'), $this->line('3100', false, '0.001')]),
        ] as $case => $make) {
            try {
                $make();
                $this->fail("Expected refusal: $case");
            } catch (LedgerException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_currency_restricted_accounts_only_take_their_currency(): void
    {
        $usd = $this->moneyAccount($this->hold, 'USD');

        $this->expectException(LedgerException::class);
        $this->draft([
            new LineInput($usd->glAccount, true, 'EUR', BigDecimal::of('10'), BigDecimal::one()),
            $this->line('3100', false, '10'),
        ]);
    }

    public function test_functional_amounts_use_the_rate_and_round_to_the_currency(): void
    {
        $usd = $this->moneyAccount($this->hold, 'USD');

        $entry = $this->draft([
            new LineInput($usd->glAccount, true, 'USD', BigDecimal::of('100.01'), BigDecimal::of('0.9234')),
            $this->line('3100', false, '92.35'),
        ]);

        $line = $entry->lines()->first();
        $this->assertSame('92.35', (string) BigDecimal::of($line->debit)->strippedOfTrailingZeros()); // 100.01 × 0.9234 = 92.349234 → 92.35
        $this->assertNotNull($this->ledger->post($entry, null)->number);
    }

    public function test_posted_entries_are_immutable(): void
    {
        $posted = $this->ledger->post($this->draft([$this->line('6400', true, '10'), $this->line('3100', false, '10')]), null);

        foreach ([
            fn () => $this->ledger->post($posted, null),
            fn () => $this->ledger->updateDraft($posted, CarbonImmutable::parse('2026-01-15'), 'x', [$this->line('6400', true, '1'), $this->line('3100', false, '1')], null),
            fn () => $this->ledger->deleteDraft($posted, null),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Posted entry was changed');
            } catch (LedgerException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(2, $posted->fresh()->lines()->count());
    }

    public function test_reversal_mirrors_the_entry_and_can_happen_once(): void
    {
        $posted = $this->ledger->post($this->draft([$this->line('6400', true, '10'), $this->line('3100', false, '10')]), null);

        $reversal = $this->ledger->reverse($posted, CarbonImmutable::parse('2026-02-01'), null, 'Typo');

        $this->assertSame(JournalType::Reversal, $reversal->type);
        $this->assertSame($posted->id, $reversal->reversal_of_id);
        $this->assertStringContainsString('Typo', $reversal->description);
        $lines = $reversal->lines()->get();
        $this->assertSame(0, BigDecimal::of($lines[0]->debit)->compareTo(0));
        $this->assertSame(0, BigDecimal::of($lines[0]->credit)->compareTo(10));

        $this->expectException(LedgerException::class);
        $this->ledger->reverse($posted, null, null);
    }

    public function test_reversals_cannot_be_reversed_or_backdated(): void
    {
        $posted = $this->ledger->post($this->draft([$this->line('6400', true, '10'), $this->line('3100', false, '10')]), null);

        try {
            $this->ledger->reverse($posted, CarbonImmutable::parse('2026-01-01'), null);
            $this->fail('Backdated reversal accepted');
        } catch (LedgerException $e) {
            $this->assertSame('date', $e->field);
        }

        $reversal = $this->ledger->reverse($posted, null, null);
        $this->expectException(LedgerException::class);
        $this->ledger->reverse($reversal, null, null);
    }

    public function test_locked_months_refuse_postings_and_reversals(): void
    {
        $posted = $this->ledger->post($this->draft([$this->line('6400', true, '10'), $this->line('3100', false, '10')]), null);
        AccountingPeriod::query()->create(['entity_id' => $this->hold->id, 'month' => '2026-01-01'])->forceFill(['locked_at' => now()])->save();

        try {
            $this->ledger->post($this->draft([$this->line('6400', true, '1'), $this->line('3100', false, '1')], '2026-01-31'), null);
            $this->fail('Posted into a locked month');
        } catch (LedgerException $e) {
            $this->assertSame('date', $e->field);
        }

        // A reversal dated in an open month is fine — that is how a closed
        // month gets corrected.
        $this->assertNotNull($this->ledger->reverse($posted, CarbonImmutable::parse('2026-02-03'), null)->number);
    }

    public function test_drafts_can_be_edited_and_deleted(): void
    {
        $draft = $this->draft([$this->line('6400', true, '10'), $this->line('3100', false, '10')]);

        $updated = $this->ledger->updateDraft($draft, CarbonImmutable::parse('2026-01-20'), 'Edited', [$this->line('6500', true, '7'), $this->line('3100', false, '7')], null);
        $this->assertSame('Edited', $updated->description);
        $this->assertSame('6500', $updated->lines()->first()->account->code);

        $this->ledger->deleteDraft($updated, null);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertDatabaseCount('journal_lines', 0);
    }
}
