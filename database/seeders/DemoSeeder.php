<?php

namespace Database\Seeders;

use App\Enums\BudgetStatus;
use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Enums\OfficerRole;
use App\Enums\SystemRole;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Operations\RecordIntercompanyTransfer;
use App\Ledger\Operations\RecordOpeningBalance;
use App\Models\AgreementTemplate;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityGroup;
use App\Models\EntityOwnership;
use App\Models\EquityPlan;
use App\Models\ExchangeRate;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\PnlLine;
use App\Models\User;
use App\Payroll\Payroll;
use App\Pnl\Budgets;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Local/demo data only (SEED_DEMO_DATA=true). Never run in production.
 */
class DemoSeeder extends Seeder implements DemoData
{
    /**
     * One account per role: email, name, role, entity code (null = all entities).
     *
     * @var list<array{string, string, SystemRole, ?string}>
     */
    public const USERS = [
        ['finance@example.com', 'Fiona Finance', SystemRole::Finance, null],
        ['hr@example.com', 'Harry HR', SystemRole::Hr, null],
        ['manager@example.com', 'Mira Manager', SystemRole::Manager, 'OPS-UA'],
        ['auditor@example.com', 'Adam Auditor', SystemRole::Auditor, 'HOLD'],
        ['employee@example.com', 'Eve Employee', SystemRole::Employee, null],
    ];

    public static function accounts(): array
    {
        return array_map(fn (array $u) => ['email' => $u[0], 'role' => $u[2]], self::USERS);
    }

    public function run(): void
    {
        $holding = Entity::query()->firstOrCreate(['code' => 'HOLD'], [
            'name' => 'Onse Holding', 'legal_name' => 'Onse Holding Ltd', 'country' => 'CY', 'functional_currency' => 'EUR',
        ]);
        $ops = Entity::query()->firstOrCreate(['code' => 'OPS-UA'], [
            'name' => 'Onse Ops Ukraine', 'legal_name' => 'TOV Onse Ops', 'country' => 'UA', 'functional_currency' => 'UAH',
        ]);
        $tech = Entity::query()->firstOrCreate(['code' => 'TECH-PT'], [
            'name' => 'Onse Tech Portugal', 'legal_name' => 'Onse Tech Lda', 'country' => 'PT', 'functional_currency' => 'EUR',
        ]);

        $this->seedStructure($holding, $ops, $tech);
        $this->seedFinance($holding, $ops);

        $entities = ['HOLD' => $holding, 'OPS-UA' => $ops];
        foreach (self::USERS as [$email, $name, $role, $entityCode]) {
            $user = User::query()->firstOrCreate(['email' => $email], [
                'name' => $name, 'password' => self::PASSWORD, 'is_active' => true,
            ]);
            $user->assignRole($role, $entityCode === null ? null : $entities[$entityCode]);
        }

        $this->seedPeopleAndPlanning($holding, $ops, $tech);
    }

    /**
     * Phases 4–7: people with pay, a template, a payroll draft, a budget,
     * an option plan and a recurring rent. Skipped once engagements exist.
     */
    private function seedPeopleAndPlanning(Entity $holding, Entity $ops, Entity $tech): void
    {
        if (Engagement::query()->exists()) {
            return;
        }
        $owner = User::query()->owners()->first() ?? User::query()->first();
        if ($owner === null) {
            return;
        }
        $today = CarbonImmutable::today();
        $month = $today->startOfMonth();

        $hire = function (string $name, string $email, Entity $entity, string $type, string $title, string $amount, string $currency, string $start) {
            $person = Person::query()->firstOrCreate(['email' => $email], ['legal_name' => $name]);
            $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => $type, 'title' => $title, 'start_date' => $start]);
            $engagement->compensations()->create(['amount' => $amount, 'currency_code' => $currency, 'period' => 'monthly', 'effective_from' => $start, 'payout_method' => $currency === 'USDT' ? 'crypto' : 'bank']);

            return $person;
        };
        $eve = $hire('Eve Employee', 'employee@example.com', $holding, 'employment', 'Operations manager', '4200', 'EUR', $today->subYear()->toDateString());
        $hire('Alex Developer', 'dev@example.com', $ops, 'contractor', 'Backend developer', '3500', 'USDT', $today->subMonths(8)->toDateString());
        $hire('Oksana Designer', 'designer@example.com', $ops, 'employment', 'Product designer', '95000', 'UAH', $month->addDays(9)->toDateString());
        $hire('Rui Engineer', 'rui@example.com', $tech, 'employment', 'Engineer', '3800', 'EUR', $today->subMonths(3)->toDateString());
        if ($user = User::query()->where('email', 'employee@example.com')->first()) {
            $eve->forceFill(['user_id' => $user->id])->save();
        }

        AgreementTemplate::query()->firstOrCreate(['name' => 'Employment contract (short)'], [
            'type' => 'employment_contract',
            'body' => '<h1>Employment contract</h1><p>{{entity.legal_name}} employs {{person.legal_name}} as {{engagement.title}} from {{engagement.start_date}}.</p><p>Pay: {{compensation.amount}} {{compensation.currency}} {{compensation.period}}.</p>',
        ]);

        foreach ([$holding, $ops, $tech] as $entity) {
            app(Payroll::class)->draft($entity, $month, $owner);
        }

        $budgets = app(Budgets::class);
        $version = $budgets->create((int) $today->format('Y'), $today->format('Y').' Budget v1', $owner);
        $line = fn (string $code) => (int) PnlLine::query()->where('code', $code)->value('id');
        foreach ([[$holding, 'revenue', '96000'], [$holding, 'software', '1200'], [$holding, 'professional_fees', '6000'], [$ops, 'office', '480000'], [$tech, 'revenue', '60000']] as [$entity, $code, $annual]) {
            $budgets->spread($version, $entity, $line($code), $annual);
        }
        foreach ([$holding, $ops, $tech] as $entity) {
            $budgets->fromCompensation($version, $entity);
        }
        $budgets->transition($version, BudgetStatus::Approved, $owner);

        $plan = EquityPlan::query()->create(['entity_id' => $holding->id, 'name' => 'ESOP 2025', 'share_class' => 'Ordinary', 'pool_size' => 100000]);
        $plan->grants()->create([
            'person_id' => $eve->id, 'type' => 'options', 'quantity' => 12000, 'strike_price' => '0.10', 'strike_currency' => 'EUR',
            'grant_date' => $today->subYear()->toDateString(), 'vesting_start' => $today->subYear()->toDateString(),
            'cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 1,
        ]);

        $rentAccount = MoneyAccount::query()->where('entity_id', $ops->id)->first();
        $rentCategory = GlAccount::query()->where('entity_id', $ops->id)->where('code', '6500')->value('id');
        if ($rentAccount !== null && $rentCategory !== null) {
            $rent = new Commitment([
                'entity_id' => $ops->id, 'type' => 'expense', 'money_account_id' => $rentAccount->id, 'category_id' => $rentCategory,
                'amount' => '42000', 'description' => 'Office rent, Kyiv', 'every_months' => 1, 'next_date' => $month->addMonth()->toDateString(),
                'currency_code' => $rentAccount->currency_code, 'payment_method' => 'transfer', 'grace_days' => 7, 'creates_drafts' => true,
            ]);
            $rent->created_by = $owner->id;
            $rent->updated_by = $owner->id;
            $rent->anchor_date = $rent->next_date;
            $rent->save();
            $rent->responsibles()->sync([$owner->id]);
        }
    }

    private function seedStructure(Entity $holding, Entity $ops, Entity $tech): void
    {
        $holding->update(['legal_form' => 'Private limited company', 'registration_number' => 'HE 412345', 'incorporation_date' => '2021-03-15']);
        $ops->update(['legal_form' => 'TOV', 'registration_number' => '44556677', 'incorporation_date' => '2022-01-10']);
        $tech->update(['legal_form' => 'Lda', 'registration_number' => '515 123 456', 'incorporation_date' => '2023-06-01']);

        $founder = Person::query()->firstOrCreate(['email' => 'founder@example.com'], ['legal_name' => 'Olena Founder', 'citizenship' => 'UA']);
        $partner = Person::query()->firstOrCreate(['email' => 'partner@example.com'], ['legal_name' => 'Marco Partner', 'citizenship' => 'PT']);
        $director = Person::query()->firstOrCreate(['email' => 'director@example.com'], ['legal_name' => 'Ivan Director', 'citizenship' => 'UA']);

        if (EntityOwnership::query()->exists()) {
            return;
        }

        $own = fn (Entity $entity, array $owner, string $pct, string $from = '2023-01-01') => EntityOwnership::create([
            'entity_id' => $entity->id, ...$owner, 'percentage' => $pct, 'effective_from' => $from, 'share_class' => 'Ordinary',
        ]);
        $own($holding, ['owner_person_id' => $founder->id], '70');
        $own($holding, ['owner_person_id' => $partner->id], '30');
        $own($ops, ['owner_entity_id' => $holding->id], '100');
        $own($tech, ['owner_entity_id' => $holding->id], '80');
        $own($tech, ['owner_person_id' => $partner->id], '20');

        $holding->officers()->create(['person_id' => $founder->id, 'role' => OfficerRole::Director, 'can_sign' => true, 'effective_from' => '2021-03-15']);
        $ops->officers()->create(['person_id' => $director->id, 'role' => OfficerRole::Director, 'title' => 'Director', 'can_sign' => true, 'effective_from' => '2022-01-10']);
        $tech->officers()->create(['person_id' => $partner->id, 'role' => OfficerRole::LegalRepresentative, 'can_sign' => true, 'effective_from' => '2023-06-01']);

        $eu = EntityGroup::query()->firstOrCreate(['name' => 'EU'], ['color' => 'blue']);
        $eu->entities()->syncWithoutDetaching([$holding->id, $tech->id]);
        EntityGroup::query()->firstOrCreate(['name' => 'Operations'], ['color' => 'amber'])->entities()->syncWithoutDetaching([$ops->id]);
    }

    /**
     * A few accounts, rates and transactions so the finance screens have
     * something to show. Skipped once any journal entry exists.
     */
    private function seedFinance(Entity $holding, Entity $ops): void
    {
        if (JournalEntry::query()->exists()) {
            return;
        }

        $owner = User::query()->owners()->first() ?? User::query()->first();
        if ($owner === null) {
            return;
        }

        // Static demo rates for the last 10 days (no network in seeders).
        $today = CarbonImmutable::today();
        // The last 10 days, plus each month end of the past 13 months (P&L conversion).
        $days = array_map(fn (int $i) => $today->subDays($i)->toDateString(), range(0, 9));
        foreach (range(1, 13) as $m) {
            $days[] = $today->subMonthsNoOverflow($m)->endOfMonth()->toDateString();
        }
        foreach (['USD' => '0.92', 'UAH' => '0.0222', 'USDT' => '0.919', 'GBP' => '1.17'] as $code => $eur) {
            foreach ($days as $day) {
                if (! ExchangeRate::query()->where('currency_code', $code)->whereDate('date', $day)->exists()) {
                    ExchangeRate::query()->create(['currency_code' => $code, 'date' => $day, 'eur_value' => $eur, 'source' => 'manual']);
                }
            }
        }

        $account = function (Entity $entity, string $name, string $currency, MoneyAccountType $type) {
            $gl = ChartOfAccounts::createChild(ChartOfAccounts::system($entity, $type->parentSystemKey()), "$name ($currency)", ['currency_code' => $currency]);

            return MoneyAccount::query()->create(['entity_id' => $entity->id, 'gl_account_id' => $gl->id, 'name' => $name, 'type' => $type, 'currency_code' => $currency])->load('entity', 'glAccount');
        };

        $bank = $account($holding, 'Revolut', 'EUR', MoneyAccountType::Bank);
        $wallet = $account($holding, 'Treasury wallet', 'USDT', MoneyAccountType::CryptoWallet);
        $uaBank = $account($ops, 'PrivatBank', 'UAH', MoneyAccountType::Bank);

        $start = $today->subDays(9);
        app(RecordOpeningBalance::class)->handle($bank, BigDecimal::of('25000'), $start, null, $owner);
        app(RecordOpeningBalance::class)->handle($wallet, BigDecimal::of('12000'), $start, null, $owner);

        $figma = Counterparty::query()->firstOrCreate(['name' => 'Figma'], ['kind' => 'vendor']);
        $client = Counterparty::query()->firstOrCreate(['name' => 'Acme Client GmbH'], ['kind' => 'customer']);
        $code = fn (Entity $e, string $c) => GlAccount::query()->where('entity_id', $e->id)->where('code', $c)->value('id');

        app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $holding->id, 'date' => $today->subDays(6)->toDateString(), 'money_account_id' => $bank->id,
            'category_id' => $code($holding, '4200'), 'amount' => '8400', 'counterparty_id' => $client->id, 'description' => 'Consulting, invoice 2026-014',
        ], $owner, post: true);
        app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $holding->id, 'date' => $today->subDays(4)->toDateString(), 'money_account_id' => $bank->id,
            'category_id' => $code($holding, '6400'), 'amount' => '75', 'counterparty_id' => $figma->id, 'description' => 'Figma team plan',
        ], $owner, post: true);
        app(RecordIntercompanyTransfer::class)->handle([
            'from_entity_id' => $holding->id, 'to_entity_id' => $ops->id, 'date' => $today->subDays(3)->toDateString(),
            'from_account_id' => $bank->id, 'to_account_id' => $uaBank->id, 'amount_from' => '5000', 'amount_to' => '225000',
            'description' => 'Monthly funding of Ukrainian operations',
        ], $owner, post: true);
        app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $ops->id, 'date' => $today->subDays(1)->toDateString(), 'money_account_id' => $uaBank->id,
            'category_id' => $code($ops, '6500'), 'amount' => '42000', 'description' => 'Office rent, Kyiv',
        ], $owner, post: false);
    }
}
