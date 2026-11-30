<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordIntercompanyTransfer;
use App\Ledger\Operations\RecordManualJournal;
use App\Ledger\Operations\RecordOpeningBalance;
use App\Ledger\Operations\RecordTransfer;
use App\Ledger\Reports\Balances;
use App\Ledger\Reports\TrialBalance;
use App\Models\JournalEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

class OperationsTest extends LedgerTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->owner();
    }

    /** @return array<string, string> account code => signed functional balance */
    private function balances(JournalEntry $entry): array
    {
        return $entry->lines()->with('account')->get()
            ->mapWithKeys(fn ($l) => [$l->account->code => (string) BigDecimal::of($l->debit)->minus($l->credit)->strippedOfTrailingZeros()])
            ->all();
    }

    public function test_expense_in_the_functional_currency(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);

        $entry = app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '49.90', 'description' => 'Figma',
        ], $this->user, post: true);

        $this->assertTrue($entry->isPosted());
        $this->assertEquals(['6400' => '49.9', $bank->glAccount->code => '-49.9'], $this->balances($entry));
    }

    public function test_expense_from_a_foreign_currency_account_uses_the_days_rate(): void
    {
        $hold = $this->entity();
        $usd = $this->moneyAccount($hold, 'USD');
        $this->rate('USD', '0.92', '2026-01-13'); // weekend lookback: latest on/before the date

        $entry = app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $usd->id,
            'category_id' => $this->account($hold, '6300')->id, 'amount' => '100', 'description' => 'Ads',
        ], $this->user, post: true);

        $line = $entry->lines()->first();
        $this->assertSame('USD', $line->currency_code);
        $this->assertSame(0, BigDecimal::of($line->debit)->compareTo('92'));
        $this->assertSame(0, BigDecimal::of($line->rate)->compareTo('0.92'));
    }

    public function test_missing_rate_is_a_clear_error_and_override_works(): void
    {
        $hold = $this->entity();
        $usd = $this->moneyAccount($hold, 'USD');
        $input = [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $usd->id,
            'category_id' => $this->account($hold, '6300')->id, 'amount' => '100', 'description' => 'Ads',
        ];

        try {
            app(RecordCashflow::class)->handle(JournalType::Expense, $input, $this->user, post: false);
            $this->fail('Expected a missing-rate error');
        } catch (LedgerException $e) {
            $this->assertSame('rate', $e->field);
        }

        $entry = app(RecordCashflow::class)->handle(JournalType::Expense, [...$input, 'rate' => '0.95'], $this->user, post: false);
        $this->assertSame(0, BigDecimal::of($entry->lines()->first()->debit)->compareTo('95'));
    }

    public function test_income_goes_into_the_account(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);

        $entry = app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '4200')->id, 'amount' => '1000', 'description' => 'Invoice 7',
        ], $this->user, post: true);

        $this->assertEquals([$bank->glAccount->code => '1000', '4200' => '-1000'], $this->balances($entry));
    }

    public function test_owner_money_books_to_the_balance_sheet_not_the_pnl(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $in = fn (string $code, JournalType $type) => app(RecordCashflow::class)->handle($type, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, $code)->id, 'amount' => '500', 'description' => 'Owner money',
        ], $this->user, post: true);

        // Money in from owners: a contribution (equity) or a shareholder loan (liability).
        $this->assertEquals([$bank->glAccount->code => '500', '3150' => '-500'], $this->balances($in('3150', JournalType::Income)));
        $this->assertEquals([$bank->glAccount->code => '500', '2550' => '-500'], $this->balances($in('2550', JournalType::Income)));
        // Money out to owners: repaying the loan, paying a dividend.
        $this->assertEquals([$bank->glAccount->code => '-500', '2550' => '500'], $this->balances($in('2550', JournalType::Expense)));
        $this->assertEquals([$bank->glAccount->code => '-500', '3300' => '500'], $this->balances($in('3300', JournalType::Expense)));

        // Engine-only and P&L-of-the-other-side accounts stay refused.
        foreach (['3200', '3900', '1990', '7100'] as $code) {
            try {
                $in($code, JournalType::Income);
                $this->fail("{$code} must not be a category");
            } catch (LedgerException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_category_must_match_the_operation(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);

        $this->expectException(LedgerException::class);
        app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '4200')->id, 'amount' => '10', 'description' => 'x',
        ], $this->user, post: false);
    }

    public function test_cross_currency_transfer_books_the_exchange_difference(): void
    {
        $hold = $this->entity();
        $eur = $this->moneyAccount($hold, 'EUR', name: 'EUR bank');
        $usdt = $this->moneyAccount($hold, 'USDT', MoneyAccountType::CryptoWallet, 'Wallet');
        $this->rate('USDT', '0.91', '2026-01-15');

        // Bought 1 090 USDT for 1 000 EUR; at the day's rate they are worth 991.90 EUR → 8.10 loss.
        $entry = app(RecordTransfer::class)->handle([
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'from_account_id' => $eur->id, 'to_account_id' => $usdt->id,
            'amount_from' => '1000', 'amount_to' => '1090', 'description' => 'Buy USDT',
        ], $this->user, post: true);

        $this->assertEquals([
            $usdt->glAccount->code => '991.9',
            $eur->glAccount->code => '-1000',
            '7100' => '8.1',
        ], $this->balances($entry));
    }

    public function test_same_currency_transfer_needs_matching_amounts(): void
    {
        $hold = $this->entity();
        $a = $this->moneyAccount($hold, name: 'A');
        $b = $this->moneyAccount($hold, name: 'B');

        $entry = app(RecordTransfer::class)->handle([
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'from_account_id' => $a->id, 'to_account_id' => $b->id,
            'amount_from' => '250', 'description' => 'Top up',
        ], $this->user, post: true);
        $this->assertCount(2, $this->balances($entry));

        $this->expectException(LedgerException::class);
        app(RecordTransfer::class)->handle([
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'from_account_id' => $a->id, 'to_account_id' => $b->id,
            'amount_from' => '250', 'amount_to' => '249', 'description' => 'x',
        ], $this->user, post: false);
    }

    public function test_intercompany_transfer_posts_a_linked_pair(): void
    {
        $hold = $this->entity('HOLD', 'EUR');
        $ua = $this->entity('OPSUA', 'UAH');
        $eur = $this->moneyAccount($hold);
        $uah = $this->moneyAccount($ua, 'UAH');
        $this->rate('UAH', '0.0225', '2026-01-15');

        [$a, $b] = app(RecordIntercompanyTransfer::class)->handle([
            'from_entity_id' => $hold->id, 'to_entity_id' => $ua->id, 'date' => '2026-01-15',
            'from_account_id' => $eur->id, 'to_account_id' => $uah->id,
            'amount_from' => '1000', 'amount_to' => '44000', 'description' => 'Funding',
        ], $this->user, post: true);

        $this->assertSame($a->group_uuid, $b->group_uuid);
        $this->assertTrue($a->isPosted() && $b->isPosted());
        $this->assertSame('1401', $a->lines()->first()->account->code); // Due from OPSUA
        $this->assertSame('Due from OPSUA', $a->lines()->first()->account->name);
        $this->assertSame('2401', $b->lines()->get()[1]->account->code); // Due to HOLD
        $this->assertSame(0, BigDecimal::of($b->lines()->first()->debit)->compareTo('44000'));

        $this->assertTrue(app(TrialBalance::class)->build($ua, CarbonImmutable::parse('2026-01-31'))['balanced']);
    }

    public function test_manual_journal_absorbs_only_rounding(): void
    {
        $hold = $this->entity();
        $this->rate('USD', '0.333333', '2026-01-15');
        $lines = fn (string $credit) => [
            ['account_id' => $this->account($hold, '1500')->id, 'side' => 'debit', 'amount' => '10', 'currency' => 'USD'],
            ['account_id' => $this->account($hold, '1500')->id, 'side' => 'debit', 'amount' => '10', 'currency' => 'USD'],
            ['account_id' => $this->account($hold, '3100')->id, 'side' => 'credit', 'amount' => $credit],
        ];

        // 2 × round(3.33333) = 6.66 vs 6.67 credit → 0.01 rounding line.
        $entry = app(RecordManualJournal::class)->handle(['entity_id' => $hold->id, 'date' => '2026-01-15', 'description' => 'x', 'lines' => $lines('6.67')], $this->user, post: true);
        $this->assertSame('0.01', $this->balances($entry)['7100']);

        $this->expectException(LedgerException::class);
        app(RecordManualJournal::class)->handle(['entity_id' => $hold->id, 'date' => '2026-01-15', 'description' => 'x', 'lines' => $lines('7')], $this->user, post: false);
    }

    public function test_opening_balances_and_personal_accounts(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $personal = $this->moneyAccount($hold, 'EUR', MoneyAccountType::Personal, 'Olena');

        app(RecordOpeningBalance::class)->handle($bank, BigDecimal::of('5000'), CarbonImmutable::parse('2026-01-01'), null, $this->user);
        app(RecordOpeningBalance::class)->handle($personal, BigDecimal::of('300'), CarbonImmutable::parse('2026-01-01'), null, $this->user);

        // Olena pays a 120 EUR subscription herself…
        app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-10', 'money_account_id' => $personal->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '120', 'description' => 'Paid by Olena',
        ], $this->user, post: true);
        // …and is reimbursed 200.
        app(RecordTransfer::class)->handle([
            'entity_id' => $hold->id, 'date' => '2026-01-11', 'from_account_id' => $bank->id, 'to_account_id' => $personal->id,
            'amount_from' => '200', 'description' => 'Reimbursement',
        ], $this->user, post: true);

        $sums = app(Balances::class)->forAccounts(collect([$bank->fresh(['entity']), $personal->fresh(['entity'])]), CarbonImmutable::parse('2026-01-31'), 'EUR');
        $this->assertSame('4800', $sums[$bank->id]['native']);
        $this->assertSame('220', $sums[$personal->id]['native']); // 300 + 120 − 200 still owed to Olena

        $tb = app(TrialBalance::class)->build($hold, CarbonImmutable::parse('2026-01-31'));
        $this->assertTrue($tb['balanced']);
    }

    public function test_draft_edit_keeps_the_entry_and_reposts(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $input = [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '10', 'description' => 'Draft',
        ];

        $draft = app(RecordCashflow::class)->handle(JournalType::Expense, $input, $this->user, post: false);
        $saved = app(RecordCashflow::class)->handle(JournalType::Expense, [...$input, 'amount' => '12'], $this->user, post: true, draft: $draft);

        $this->assertSame($draft->id, $saved->id);
        $this->assertTrue($saved->isPosted());
        $this->assertSame('12', $saved->meta['amount']);
        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertNotNull(app(Ledger::class));
    }
}
