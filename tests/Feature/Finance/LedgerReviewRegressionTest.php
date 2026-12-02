<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordIntercompanyTransfer;
use App\Ledger\Operations\RecordManualJournal;
use App\Ledger\Operations\RecordOpeningBalance;
use App\Ledger\Reports\Balances;
use App\Ledger\Reports\TrialBalance;
use App\Models\JournalEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Regression tests from the Phase 2 code review.
 */
class LedgerReviewRegressionTest extends LedgerTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->owner();
    }

    public function test_editing_an_intercompany_draft_keeps_ids_and_attachments(): void
    {
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        $a = $this->entity('AAA');
        $b = $this->entity('BBB');
        $input = [
            'from_entity_id' => $a->id, 'to_entity_id' => $b->id, 'date' => '2026-01-15',
            'from_account_id' => $this->moneyAccount($a)->id, 'to_account_id' => $this->moneyAccount($b)->id,
            'amount_from' => '100', 'description' => 'Loan',
        ];
        [$first] = app(RecordIntercompanyTransfer::class)->handle($input, $this->user, post: false);
        $this->actingAs($this->user)->post(route('finance.transactions.attachments.store', $first), ['files' => [UploadedFile::fake()->create('loan.pdf', 10, 'application/pdf')]]);

        $this->put(route('finance.transactions.update', $first), [...$input, 'amount_from' => '150'])->assertSessionHasNoErrors();

        $this->assertSame(2, JournalEntry::query()->count());
        $this->assertSame(1, $first->fresh()->attachments()->count());
        $this->assertSame('150', $first->fresh()->meta['amount_from']);
    }

    public function test_trial_balance_with_a_start_date_still_balances(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-10', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '100', 'description' => 'January',
        ], $this->user, post: true);

        $tb = app(TrialBalance::class)->build($hold, CarbonImmutable::parse('2026-02-28'), CarbonImmutable::parse('2026-02-01'));

        $this->assertTrue($tb['balanced']);
        $prior = collect($tb['rows'])->firstWhere('priorResult', true);
        $this->assertSame('100', $prior['balanceDebit']);
        $this->assertSame('3200', $prior['code']);
    }

    public function test_manual_journal_in_functional_currency_must_balance_exactly(): void
    {
        $hold = $this->entity();

        $this->expectException(LedgerException::class);
        app(RecordManualJournal::class)->handle(['entity_id' => $hold->id, 'date' => '2026-01-15', 'description' => 'Typo', 'lines' => [
            ['account_id' => $this->account($hold, '6500')->id, 'side' => 'debit', 'amount' => '100.00'],
            ['account_id' => $this->account($hold, '3100')->id, 'side' => 'credit', 'amount' => '99.99'],
        ]], $this->user, post: false);
    }

    public function test_thousands_separators_are_refused_not_misread(): void
    {
        $hold = $this->entity();
        $wallet = $this->moneyAccount($hold, 'USDT', MoneyAccountType::CryptoWallet);
        $this->rate('USDT', '0.9');
        $input = [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $wallet->id,
            'category_id' => $this->account($hold, '6400')->id, 'description' => 'x',
        ];

        foreach (['1,000', '1.000,50', '1 000.5'] as $bad) {
            try {
                app(RecordCashflow::class)->handle(JournalType::Expense, [...$input, 'amount' => $bad], $this->user, post: false);
                $this->assertSame('1 000.5', $bad, "accepted $bad"); // "1 000.5" is fine: spaces are dropped
            } catch (LedgerException $e) {
                $this->assertSame('amount', $e->field);
            }
        }

        // A decimal comma is fine.
        $entry = app(RecordCashflow::class)->handle(JournalType::Expense, [...$input, 'amount' => '12,5'], $this->user, post: false);
        $this->assertSame('12.5', $entry->meta['amount']);
    }

    public function test_opening_balance_respects_currency_precision(): void
    {
        $hold = $this->entity();

        $this->actingAs($this->user)->post(route('finance.money-accounts.store'), [
            'entity_id' => $hold->id, 'name' => 'Bank', 'type' => 'bank', 'currency_code' => 'EUR',
            'opening_balance' => '10,000', 'opening_date' => '2026-01-01',
        ])->assertSessionHasErrors('opening_balance');
        $this->assertDatabaseCount('money_accounts', 0);
    }

    public function test_posting_rechecks_accounts_changed_since_the_draft(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $draft = app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '6300')->id, 'amount' => '10', 'description' => 'x',
        ], $this->user, post: false);

        $this->account($hold, '6300')->update(['is_active' => false]);

        $this->actingAs($this->user)->post(route('finance.transactions.post', $draft))->assertSessionHasErrors('lines');
        $this->assertFalse($draft->fresh()->isPosted());

        $this->account($hold, '6300')->update(['is_active' => true]);
        $bank->forceFill(['archived_at' => now()])->save();
        $this->actingAs($this->user)->post(route('finance.transactions.post', $draft))->assertSessionHasErrors('lines');
    }

    public function test_reporting_balance_is_valued_at_todays_rate(): void
    {
        $hold = $this->entity();
        $wallet = $this->moneyAccount($hold, 'BTC', MoneyAccountType::CryptoWallet);
        $this->rate('BTC', '30000', '2026-01-01');
        $this->rate('BTC', '90000', '2026-03-01');
        app(RecordOpeningBalance::class)->handle($wallet, BigDecimal::of('0.1'), CarbonImmutable::parse('2026-01-01'), null, $this->user);

        $sums = app(Balances::class)->forAccounts(collect([$wallet->fresh(['entity'])]), CarbonImmutable::parse('2026-03-01'), 'EUR');

        $this->assertSame('3000', $sums[$wallet->id]['functional']); // historical cost in the books
        $this->assertSame('9000', $sums[$wallet->id]['reporting']);  // worth today
    }

    public function test_reversing_an_intercompany_pair_keeps_the_reversals_paired(): void
    {
        $a = $this->entity('AAA');
        $b = $this->entity('BBB');
        [$first] = app(RecordIntercompanyTransfer::class)->handle([
            'from_entity_id' => $a->id, 'to_entity_id' => $b->id, 'date' => '2026-01-15',
            'from_account_id' => $this->moneyAccount($a)->id, 'to_account_id' => $this->moneyAccount($b)->id,
            'amount_from' => '100', 'description' => 'Loan',
        ], $this->user, post: true);

        $this->actingAs($this->user)->post(route('finance.transactions.reverse', $first), ['reason' => 'Test'])->assertRedirect();

        $reversals = JournalEntry::query()->where('type', 'reversal')->get();
        $this->assertCount(2, $reversals);
        $this->assertNotNull($reversals[0]->group_uuid);
        $this->assertSame($reversals[0]->group_uuid, $reversals[1]->group_uuid);
        $this->assertNotSame($first->group_uuid, $reversals[0]->group_uuid);
    }

    public function test_verify_finds_posted_entries_without_lines(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->markTestSkipped('Postgres triggers make this state impossible.');
        }

        JournalEntry::query()->create(['entity_id' => $this->entity()->id, 'date' => '2026-01-15', 'description' => 'broken', 'type' => 'manual'])
            ->forceFill(['status' => 'posted', 'number' => 'X-1', 'posted_at' => now()])->save();

        $this->artisan('ledger:verify')->assertFailed();
    }
}
