<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Reports\AccountStatement;
use App\Ledger\Reports\TrialBalance;
use Carbon\CarbonImmutable;

class ReportsTest extends LedgerTestCase
{
    public function test_statement_has_opening_running_and_closing_balances(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $user = $this->owner();
        $expense = fn (string $date, string $amount) => app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => $date, 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => $amount, 'description' => "Spend $amount",
        ], $user, post: true);
        $income = app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $hold->id, 'date' => '2025-12-20', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '4200')->id, 'amount' => '1000', 'description' => 'Fee',
        ], $user, post: true);
        $expense('2026-01-05', '100');
        $expense('2026-01-20', '50');
        // Drafts never count.
        app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-21', 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '999', 'description' => 'Draft',
        ], $user, post: false);

        $report = app(AccountStatement::class)->build($bank->glAccount, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31'));

        $this->assertSame('1000', $report['opening']);
        $this->assertSame(['900', '850'], array_column($report['lines'], 'balance'));
        $this->assertSame('850', $report['closing']);
        $this->assertSame('850', $report['closingNative']);
        $this->assertNotNull($income);
    }

    public function test_trial_balance_balances_and_period_view_limits_pnl(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold);
        $user = $this->owner();
        foreach (['2025-12-10' => '300', '2026-01-10' => '200'] as $date => $amount) {
            app(RecordCashflow::class)->handle(JournalType::Expense, [
                'entity_id' => $hold->id, 'date' => $date, 'money_account_id' => $bank->id,
                'category_id' => $this->account($hold, '6400')->id, 'amount' => $amount, 'description' => 'x',
            ], $user, post: true);
        }

        $all = app(TrialBalance::class)->build($hold, CarbonImmutable::parse('2026-01-31'));
        $this->assertTrue($all['balanced']);
        $this->assertSame('500', collect($all['rows'])->firstWhere('code', '6400')['balanceDebit']);

        // From 2026: expenses show the year's movement, the bank keeps its cumulative balance.
        $ytd = app(TrialBalance::class)->build($hold, CarbonImmutable::parse('2026-01-31'), CarbonImmutable::parse('2026-01-01'));
        $this->assertSame('200', collect($ytd['rows'])->firstWhere('code', '6400')['balanceDebit']);
        $this->assertSame('500', collect($ytd['rows'])->firstWhere('code', $bank->glAccount->code)['balanceCredit']);
    }

    public function test_ledger_verify_command(): void
    {
        $this->artisan('ledger:verify')->assertSuccessful();
    }
}
