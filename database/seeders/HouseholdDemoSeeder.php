<?php

namespace Database\Seeders;

use App\Commitments\Commitments;
use App\Enums\BudgetStatus;
use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Ledger\MoneyAccounts;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordTransfer;
use App\Ledger\Operations\RecordValue;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\PnlLine;
use App\Models\User;
use App\Pnl\Budgets;
use App\Setup\Setup;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * A family with four months behind it: shared books, private ones, a flat with
 * a mortgage, a budget and payments to come. Dates are relative to today.
 * Sample data only (SEED_DEMO_DATA=true); skipped once there are books.
 */
class HouseholdDemoSeeder extends Seeder implements DemoData
{
    public static function accounts(): array
    {
        return [
            ['email' => 'adult@example.com', 'role' => SystemRole::Adult],
            ['email' => 'viewer@example.com', 'role' => SystemRole::Viewer],
        ];
    }

    public function run(): void
    {
        $owner = User::query()->owners()->first();
        if ($owner === null || Entity::query()->exists()) {
            return;
        }
        $today = CarbonImmutable::today();
        $first = $today->startOfMonth()->subMonths(4);

        $home = app(Setup::class)->createBooks('Our home', 'EUR', 'en');
        $own = Entity::query()->create(['code' => 'BO', 'name' => 'Bo’s own', 'functional_currency' => 'EUR']);

        $family = [];
        foreach (self::accounts() as $account) {
            $family[] = $user = User::query()->firstOrCreate(['email' => $account['email']], [
                'name' => $account['role'] === SystemRole::Adult ? 'Bo' : 'Kim', 'password' => self::PASSWORD, 'is_active' => true,
            ]);
            $user->assignRole($account['role'], $home);
        }
        $bo = $family[0];
        $bo->assignRole(SystemRole::Adult, $own);

        $open = fn (Entity $books, string $name, MoneyAccountType $type, string $balance) => app(MoneyAccounts::class)->open($books, $type, [
            'name' => $name, 'currency_code' => 'EUR', 'opening_balance' => $balance, 'opening_date' => $first->toDateString(),
        ], $owner)['account'];
        $bank = $open($home, 'Family account', MoneyAccountType::Bank, '3200');
        $card = $open($home, 'Visa', MoneyAccountType::Card, '-240');
        $savings = $open($home, 'Savings', MoneyAccountType::Bank, '9500');
        $cash = $open($home, 'Cash', MoneyAccountType::Cash, '150');
        $bos = $open($own, 'Bo’s account', MoneyAccountType::Bank, '620');

        // Flat and mortgage: what we own and owe, on the net worth page.
        $value = fn (string $kind, string $name, string $amount) => app(RecordValue::class)->handle($home, [
            'kind_id' => $this->account($home, $kind), 'name' => $name, 'amount' => $amount, 'date' => $first->toDateString(),
        ], $owner);
        $value('1700', 'Flat', '265000');
        $value('2500', 'Mortgage', '148000');

        foreach (range(0, 4) as $m) {
            $this->month($home, $first->addMonths($m), $m, $today, $owner, $bank, $card, $savings, $cash);
            $this->record($own, JournalType::Expense, $first->addMonths($m)->addDays(8), $today, $bo, $bos, '5530', (string) (35 + 5 * $m), 'Climbing');
        }

        $this->budget($home, $owner, $today);
        $this->commitments($home, $owner, $today, $bank, $card);
        Setup::finish();
    }

    private function month(Entity $home, CarbonImmutable $month, int $m, CarbonImmutable $today, User $owner, MoneyAccount $bank, MoneyAccount $card, MoneyAccount $savings, MoneyAccount $cash): void
    {
        $out = fn (int $day, MoneyAccount $from, string $code, string $amount, string $what, ?string $payee = null) => $this->record($home, JournalType::Expense, $month->addDays($day - 1), $today, $owner, $from, $code, $amount, $what, $payee);
        $this->record($home, JournalType::Income, $month, $today, $owner, $bank, '4010', '3450', 'Salary', 'Ana’s work');
        $this->record($home, JournalType::Income, $month->addDays(4), $today, $owner, $bank, '4010', '1900', 'Salary', 'Bo’s work');

        $out(1, $bank, '7300', '410', 'Mortgage interest', 'City Bank');
        $out(3, $bank, '5020', (string) (118 + 9 * $m), 'Electricity and water', 'City Utilities');
        $out(3, $bank, '5030', '49', 'Internet and phones', 'Telecom');
        foreach ([2 => '142.30', 9 => '131.85', 16 => '156.10', 23 => '127.45'] as $day => $amount) {
            $out($day, $card, '5110', $amount, 'Groceries', 'Supermarket');
        }
        $out(6, $card, '5120', (string) (64 + 7 * $m), 'Dinner out');
        $out(7, $bank, '5310', '380', 'Kindergarten', 'Kindergarten');
        $out(10, $card, '5210', '71.20', 'Fuel');
        $out(12, $card, '5610', '27.98', 'Films and music');
        $out(14, $cash, '5810', '25', 'Birthday present');
        if ($m === 2) {
            $out(18, $card, '5710', '486', 'Flights for the holiday');
        }
        $move = function (int $day, MoneyAccount $to, string $amount, string $what) use ($home, $month, $today, $owner, $bank) {
            $date = $month->addDays($day - 1);
            if ($date->lte($today)) {
                app(RecordTransfer::class)->handle([
                    'entity_id' => $home->id, 'date' => $date->toDateString(), 'from_account_id' => $bank->id, 'to_account_id' => $to->id,
                    'amount_from' => $amount, 'amount_to' => $amount, 'description' => $what,
                ], $owner, post: true);
            }
        };
        $move(5, $savings, '500', 'To savings');
        $move(25, $card, '700', 'Card payment');
        $move(13, $cash, '60', 'Cash');
    }

    private function record(Entity $books, JournalType $type, CarbonImmutable $date, CarbonImmutable $today, User $user, MoneyAccount $account, string $code, string $amount, string $what, ?string $payee = null): void
    {
        if ($date->gt($today)) {
            return;
        }
        app(RecordCashflow::class)->handle($type, [
            'entity_id' => $books->id, 'date' => $date->toDateString(), 'money_account_id' => $account->id, 'category_id' => $this->account($books, $code),
            'amount' => $amount, 'description' => $what,
            'counterparty_id' => $payee === null ? null : Counterparty::query()->firstOrCreate(['name' => $payee], ['kind' => $type === JournalType::Income ? 'customer' : 'vendor'])->id,
        ], $user, post: true);
    }

    private function account(Entity $books, string $code): int
    {
        return (int) GlAccount::query()->where('entity_id', $books->id)->where('code', $code)->value('id');
    }

    private function budget(Entity $home, User $owner, CarbonImmutable $today): void
    {
        $budgets = app(Budgets::class);
        $version = $budgets->create($today->year, $today->format('Y').' plan', $owner);
        $monthly = ['income' => 5350, 'housing' => 190, 'food' => 620, 'transport' => 90, 'children' => 400, 'subscriptions' => 30, 'giving' => 40, 'trips' => 150, 'other' => 420];
        foreach ($monthly as $code => $amount) {
            $budgets->spread($version, $home, (int) PnlLine::query()->where('code', $code)->value('id'), (string) ($amount * 12));
        }
        $budgets->transition($version, BudgetStatus::Approved, $owner);
    }

    private function commitments(Entity $home, User $owner, CarbonImmutable $today, MoneyAccount $bank, MoneyAccount $card): void
    {
        foreach ([['Kindergarten', $bank, '5310', '380', 5], ['Films and music', $card, '5610', '27.98', 9], ['Home insurance', $bank, '6010', '186', 12]] as [$name, $account, $code, $amount, $days]) {
            app(Commitments::class)->save($owner, $home, [
                'type' => 'expense', 'description' => $name, 'money_account_id' => $account->id, 'category_id' => $this->account($home, $code),
                'currency_code' => 'EUR', 'amount' => $amount, 'every_months' => 1, 'next_date' => $today->addDays($days)->toDateString(),
                'payment_method' => 'direct_debit', 'responsible_ids' => [$owner->id],
            ]);
        }
    }
}
