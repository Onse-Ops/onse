<?php

namespace Tests\Feature\Modules;

use App\Actions\Holding\DeleteEntity;
use App\Audit\Audit;
use App\Commitments\PaymentMatcher;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Invoicing\InvoiceDocument;
use App\Invoicing\Invoices;
use App\Models\Agreement;
use App\Models\BankImportRow;
use App\Models\BudgetVersion;
use App\Models\Commitment;
use App\Models\ComplianceRequest;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityGroup;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\EquityPlan;
use App\Models\ExpectedPayment;
use App\Models\Invoice;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Modules\Module;
use App\Modules\Modules;
use App\Payroll\PaymentMethods;
use App\Payroll\PayoutPlan;
use App\Payroll\Payroll;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Finance\LedgerTestCase;

/**
 * Pages that stay show nothing of a module that is off, and no link into it.
 * Every check first sees the part while the module is on, so an empty page
 * can't pass for one that left something out.
 */
class ModulePagesTest extends LedgerTestCase
{
    private Entity $company;

    private MoneyAccount $bank;

    private Person $anna;

    private User $user;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-10 09:00'));
        $this->company = $this->entity('ALPHA');
        $this->bank = $this->moneyAccount($this->company);
        $this->bank->update(['pays_payroll' => true]);
        $this->owner = $this->owner();
        $this->user = $this->userWithRole(SystemRole::Employee);
        $this->anna = Person::factory()->create(['legal_name' => 'Anna Koval', 'preferred_name' => null, 'user_id' => $this->user->id]);
    }

    private function off(Module ...$modules): void
    {
        Settings::set(Modules::KEY, array_fill_keys(array_map(fn (Module $m) => $m->value, $modules), false));
        $this->app->forgetScopedInstances();
    }

    /** @return array<string, mixed> */
    private function page(User $user, string $route, mixed $params = []): array
    {
        return $this->actingAs($user->fresh())->get(route($route, $params))->assertOk()->inertiaProps();
    }

    private function engage(): Engagement
    {
        $job = Engagement::query()->create(['person_id' => $this->anna->id, 'entity_id' => $this->company->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $job->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'period' => 'monthly', 'effective_from' => '2026-01-01']);

        return $job;
    }

    private function agreement(): Agreement
    {
        $agreement = Agreement::query()->create(['entity_id' => $this->company->id, 'person_id' => $this->anna->id, 'type' => 'nda', 'title' => 'NDA', 'auto_renew' => false, 'sequential' => true]);
        $agreement->forceFill(['status' => 'sent'])->save();
        $agreement->signers()->create(['position' => 1, 'role' => 'employee', 'person_id' => $this->anna->id, 'name' => 'Anna', 'email' => 'anna@example.com'])
            ->forceFill(['status' => 'pending', 'token_hash' => hash('sha256', 'x')])->save();

        return $agreement;
    }

    private function wallet(): Wallet
    {
        $usdt = $this->moneyAccount($this->company, 'USDT', MoneyAccountType::CryptoWallet, 'Treasury');
        $wallet = Wallet::query()->create(['entity_id' => $this->company->id, 'chain' => 'tron', 'address' => 'TTreasury00000000000000000000000', 'label' => 'T', 'custodian' => 'self', 'sync_from' => '2026-01-01', 'pays_payroll' => true]);
        $wallet->tokens()->create(['token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $usdt->id]);

        return $wallet;
    }

    private function bill(Counterparty $vendor): Invoice
    {
        $invoices = app(Invoices::class);

        return $invoices->issue($invoices->saveDraft([
            'entity_id' => $this->company->id, 'kind' => 'purchase', 'counterparty_id' => $vendor->id, 'reference' => 'R1', 'currency_code' => 'EUR', 'issue_date' => '2026-06-09', 'due_date' => '2026-06-14',
            'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price' => '120', 'gl_account_id' => $this->account($this->company, '6400')->id, 'tax_rate_id' => null]],
        ], $this->owner), $this->owner);
    }

    private function commitment(?Counterparty $with, string $amount = '200'): Commitment
    {
        $this->actingAs($this->owner)->post(route('finance.commitments.store'), [
            'entity_id' => $this->company->id, 'type' => 'expense', 'description' => 'Hosting', 'counterparty_id' => $with?->id, 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->company, '6400')->id, 'amount' => $amount, 'every_months' => 1, 'next_date' => '2026-06-12',
            'payment_method' => 'card', 'responsible_ids' => [$this->owner->id],
        ])->assertSessionHasNoErrors();

        return Commitment::query()->latest('id')->firstOrFail();
    }

    public function test_the_company_page_and_list_without_ownership_and_officers(): void
    {
        EntityOwnership::query()->create(['entity_id' => $this->company->id, 'owner_person_id' => $this->anna->id, 'percentage' => '100', 'effective_from' => '2026-01-01']);
        EntityOfficer::query()->create(['entity_id' => $this->company->id, 'person_id' => $this->anna->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01']);
        $sub = $this->entity('BETA');
        EntityOwnership::query()->create(['entity_id' => $sub->id, 'owner_entity_id' => $this->company->id, 'percentage' => '100', 'effective_from' => '2026-01-01']);
        $group = EntityGroup::query()->create(['name' => 'Core', 'color' => 'blue']);
        $this->company->groups()->attach($group);

        $page = $this->page($this->owner, 'holding.entities.show', $this->company);
        $this->assertSame([1, 1, 1, 1], [count($page['shareholders']), count($page['officers']), count($page['subsidiaries']), count($page['entity']['groups'])]);
        $this->assertNotNull($page['compliance']);
        $person = $this->page($this->owner, 'persons.show', $this->anna);
        $this->assertSame([1, 1], [count($person['roles']), count($person['shareholdings'])]);
        $this->assertCount(1, $this->page($this->owner, 'holding.entities.index', ['group' => $group->id])['entities']);

        $this->off(Module::Structure);
        $page = $this->page($this->owner, 'holding.entities.show', $this->company);
        $this->assertSame([[], [], [], [], null], [$page['shareholders'], $page['officers'], $page['subsidiaries'], $page['entity']['groups'], $page['compliance']]);
        $person = $this->page($this->owner, 'persons.show', $this->anna);
        $this->assertSame([null, null], [$person['roles'], $person['shareholdings']]);
        // A group in an old link doesn't filter by something nobody can see.
        $list = $this->page($this->owner, 'holding.entities.index', ['group' => $group->id]);
        $this->assertSame([2, [], null], [count($list['entities']), $list['groups'], $list['filters']['group']]);
        $this->assertSame([], $this->page($this->owner, 'holding.entities.edit', $this->company)['groups']);
    }

    public function test_saving_a_company_keeps_its_groups_while_they_are_off(): void
    {
        $group = EntityGroup::query()->create(['name' => 'Core', 'color' => 'blue']);
        $this->company->groups()->attach($group);
        $data = ['code' => 'ALPHA', 'name' => 'Renamed', 'functional_currency' => 'EUR', 'status' => 'active', 'fiscal_year_start_month' => 1, 'country' => 'PT'];

        $this->off(Module::Structure);
        $this->actingAs($this->owner)->put(route('holding.entities.update', $this->company), $data)->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $this->company->fresh()->name);
        $this->assertSame([$group->id], $this->company->groups()->pluck('entity_groups.id')->all());

        $this->off();
        $this->actingAs($this->owner)->put(route('holding.entities.update', $this->company), $data)->assertSessionHasNoErrors();
        $this->assertSame([], $this->company->groups()->pluck('entity_groups.id')->all());
    }

    public function test_company_person_and_portal_without_employment(): void
    {
        $this->engage();
        $this->company->update(['annual_leave_days' => 20]);

        $company = $this->page($this->owner, 'holding.entities.show', $this->company);
        $this->assertNotNull($company['paysWith']);
        $this->assertNotNull($company['paysWithChoices']);
        $this->assertNotNull($company['peoplePolicy']);
        foreach ([$this->page($this->owner, 'persons.show', $this->anna), $this->page($this->user, 'portal')] as $page) {
            $this->assertCount(1, $page['engagements']);
            $this->assertNotNull($page['engagementOptions']);
            $this->assertNotNull($page['payout']);
            $this->assertNotNull($page['timeOff']);
        }
        $this->assertContains('payout', array_column($this->page($this->user, 'portal')['profile']['items'], 'key'));
        $this->assertSame('payout', $this->page($this->user, 'portal.profile', ['step' => 'payout'])['step']);
        $row = fn () => collect($this->page($this->owner, 'persons.index')['persons']['data'])->firstWhere('id', $this->anna->id);
        $this->assertSame('missing', $row()['onboarding']['payout']);

        $this->off(Module::Employment);
        $company = $this->page($this->owner, 'holding.entities.show', $this->company);
        $this->assertSame([null, null, null], [$company['paysWith'], $company['paysWithChoices'], $company['peoplePolicy']]);
        foreach ([$this->page($this->owner, 'persons.show', $this->anna), $portal = $this->page($this->user, 'portal')] as $page) {
            $this->assertSame([[], null, null, null], [$page['engagements'], $page['engagementOptions'], $page['payout'], $page['timeOff']]);
        }
        $this->assertSame([null, [], []], [$portal['payoutOptions'], $portal['comingUp'], $portal['toDecide']]);
        $this->assertNull($portal['payslips'], 'payroll needs employment');
        // Nobody is asked for payout details, and the wizard has no such step.
        $this->assertNotContains('payout', array_column($portal['profile']['items'], 'key'));
        $wizard = $this->page($this->user, 'portal.profile', ['step' => 'payout']);
        $this->assertSame(['personal', ['personal', 'tax', 'documents', 'review']], [$wizard['step'], $wizard['steps']]);
        $this->assertNull($row()['onboarding']['payout']);
    }

    public function test_people_can_be_added_without_employment_only_by_those_who_would_still_see_them(): void
    {
        $local = $this->userWithRole(SystemRole::Hr, $this->company);
        $person = ['legal_name' => 'New Person'];
        $job = ['entity_id' => $this->company->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-06-01'];
        $this->assertTrue($this->page($local, 'persons.index')['canAdd']);

        $this->off(Module::Employment);
        $this->assertFalse($this->page($local, 'persons.index')['canAdd']);
        $this->actingAs($local)->get(route('persons.create'))->assertForbidden();
        $this->actingAs($local)->post(route('persons.store'), [...$person, 'engagement' => $job])->assertForbidden();

        // For holding-wide HR the directory stays, but no engagement comes in by the back door.
        $this->assertTrue($this->page($this->owner, 'persons.index')['canAdd']);
        $this->actingAs($this->owner)->post(route('persons.store'), [...$person, 'engagement' => $job])->assertSessionHasNoErrors();
        $this->assertTrue(Person::query()->where('legal_name', 'New Person')->exists());
        $this->assertSame(0, Engagement::query()->count());
    }

    public function test_person_and_portal_without_agreements(): void
    {
        $this->engage();
        $this->agreement();
        $this->assertCount(1, $this->page($this->owner, 'persons.show', $this->anna)['agreements']);
        $portal = $this->page($this->user, 'portal');
        $this->assertSame([1, 1], [count($portal['agreements']), count($portal['toSign'])]);
        $row = fn () => collect($this->page($this->owner, 'persons.index')['persons']['data'])->firstWhere('id', $this->anna->id);
        $this->assertSame(1, $row()['onboarding']['toSign']);

        $this->off(Module::Agreements);
        $this->assertNull($this->page($this->owner, 'persons.show', $this->anna)['agreements']);
        $portal = $this->page($this->user, 'portal');
        $this->assertSame([null, []], [$portal['agreements'], $portal['toSign']]);
        $this->assertSame(0, $row()['onboarding']['toSign']);
    }

    public function test_the_portal_without_payroll_and_equity(): void
    {
        $this->engage();
        $run = app(Payroll::class)->draft($this->company, CarbonImmutable::parse('2026-05-01'), $this->owner);
        PayrollRun::query()->whereKey($run->id)->update(['status' => 'paid']);
        EquityPlan::query()->create(['entity_id' => $this->company->id, 'name' => 'ESOP', 'pool_size' => 1000])
            ->grants()->create(['person_id' => $this->anna->id, 'type' => 'options', 'quantity' => 480, 'grant_date' => '2026-01-01', 'vesting_start' => '2026-01-01', 'cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 1]);
        $portal = $this->page($this->user, 'portal');
        $this->assertSame([1, 1], [count($portal['payslips']), count($portal['grants'])]);

        $this->off(Module::Payroll, Module::Equity);
        $portal = $this->page($this->user, 'portal');
        $this->assertSame([null, []], [$portal['payslips'], $portal['grants']]);
        $this->assertCount(1, $portal['engagements'], 'employment stays');
    }

    public function test_the_wizard_asks_nothing_for_compliance_while_it_is_off(): void
    {
        EntityOfficer::query()->create(['entity_id' => $this->company->id, 'person_id' => $this->anna->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01']);
        ComplianceRequest::query()->create(['entity_id' => $this->company->id, 'person_id' => $this->anna->id, 'requested_by' => $this->owner->id, 'requirements' => ['identity']]);
        $this->assertNotSame([], $this->page($this->user, 'portal.profile')['requested']);

        $this->off(Module::Compliance);
        $this->assertSame([], $this->page($this->user, 'portal.profile')['requested']);
    }

    public function test_without_crypto_people_are_paid_to_a_bank_and_the_wallet_choice_is_kept(): void
    {
        $wallet = $this->wallet();
        $this->assertSame(['networks' => ['tron', 'ethereum'], 'bank' => true], $this->page($this->user, 'portal')['payoutOptions'], 'nobody engaged yet');
        $this->engage();
        $this->assertSame(['networks' => ['tron'], 'bank' => true], $this->page($this->user, 'portal')['payoutOptions']);
        $this->assertCount(1, $this->page($this->owner, 'holding.entities.show', $this->company)['paysWithChoices']['wallets']);

        $this->off(Module::Crypto);
        $this->assertSame(['networks' => [], 'bank' => true], $this->page($this->user, 'portal')['payoutOptions']);
        $this->actingAs($this->user)->put(route('portal.payout'), ['crypto_address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'crypto_network' => 'tron'])->assertSessionHasErrors('crypto_network');
        $company = $this->page($this->owner, 'holding.entities.show', $this->company);
        $this->assertSame([[], []], [$company['paysWith']['networks'], $company['paysWithChoices']['wallets']]);
        // The form knows no wallets, so it sends none: that must not untick them.
        $this->actingAs($this->owner)->put(route('holding.entities.pays-with.update', $this->company), ['accounts' => [], 'wallets' => []])->assertSessionHasNoErrors();
        $this->assertFalse($this->bank->fresh()->pays_payroll);
        $this->assertTrue($wallet->fresh()->pays_payroll);

        $this->off();
        $this->assertCount(1, app(PaymentMethods::class)->forEntities([$this->company->id])[$this->company->id]['networks']);
        $this->assertCount(1, $this->page($this->owner, 'finance.invoices.create')['wallets']);
        $this->off(Module::Crypto);
        $this->assertSame([], $this->page($this->owner, 'finance.invoices.create')['wallets']);
    }

    public function test_an_invoice_is_not_issued_with_a_wallet_while_crypto_is_off(): void
    {
        $wallet = $this->wallet();
        $client = Counterparty::query()->create(['name' => 'Client', 'kind' => 'customer']);
        $invoices = app(Invoices::class);
        $draft = fn () => $invoices->saveDraft([
            'entity_id' => $this->company->id, 'kind' => 'sales', 'counterparty_id' => $client->id, 'currency_code' => 'EUR', 'issue_date' => '2026-06-09', 'due_date' => '2026-06-30',
            'lines' => [['description' => 'x', 'quantity' => '1', 'unit_price' => '120', 'gl_account_id' => $this->account($this->company, '4200')->id, 'tax_rate_id' => null]],
            'payment_options' => ['accounts' => [$this->bank->id], 'wallets' => [$wallet->id]],
        ], $this->owner);
        $printed = fn (Invoice $i) => array_map(count(...), array_intersect_key(InvoiceDocument::data($i->fresh()), ['accounts' => 1, 'wallets' => 1]));
        $sent = $invoices->issue($draft(), $this->owner);
        $waiting = $draft();
        $this->assertSame(['accounts' => 1, 'wallets' => 1], $printed($waiting));

        $this->off(Module::Crypto);
        $this->assertSame(['accounts' => 1, 'wallets' => 0], $printed($waiting));
        $this->assertSame([$wallet->id], $waiting->fresh()->payment_options['wallets'], 'the draft keeps its choice');
        $issued = $invoices->issue($waiting, $this->owner);
        $this->assertSame(['accounts' => [$this->bank->id], 'wallets' => []], $issued->fresh()->payment_options);
        $this->assertSame(['accounts' => 1, 'wallets' => 1], $printed($sent), 'an issued document stays as it was sent');
    }

    public function test_a_payroll_run_says_wallets_are_off_and_suggests_none(): void
    {
        $wallet = $this->wallet();
        $this->engage()->compensations()->update(['payout_method' => 'crypto', 'currency_code' => 'USDT']);
        $this->anna->forceFill(['payout_details' => ['crypto_address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'crypto_network' => 'tron']])->save();
        $run = app(Payroll::class)->draft($this->company, CarbonImmutable::parse('2026-05-01'), $this->owner);
        $problem = fn () => $this->page($this->owner, 'payroll.show', $run)['run']['lines'][0]['payoutProblem'];
        $plan = app(PayoutPlan::class);
        $suggested = fn () => $plan->accountFor($run->lines()->firstOrFail(), $plan->accounts($run));
        $this->assertNull($problem());
        $this->assertSame($wallet->tokens()->value('money_account_id'), $suggested());

        $this->off(Module::Crypto);
        $this->assertSame('Crypto wallets are turned off.', $problem());
        $this->assertNull($suggested());
    }

    public function test_the_counterparty_page_without_invoices_and_services(): void
    {
        $acme = Counterparty::query()->create(['name' => 'Acme', 'kind' => 'vendor']);
        $this->bill($acme);
        $this->commitment($acme);
        $page = $this->page($this->owner, 'finance.counterparties.show', $acme);
        $this->assertSame([1, '120', 1, true], [$page['finance']['invoiceCount'], $page['finance']['totals']['payable'], count($page['services']['rows']), $page['canAddService']]);

        $this->off(Module::Invoicing, Module::Commitments);
        $page = $this->page($this->owner, 'finance.counterparties.show', $acme);
        $this->assertSame([0, [], '0', 0], [$page['finance']['invoiceCount'], $page['finance']['invoices'], $page['finance']['totals']['payable'], $page['finance']['overdueCount']]);
        $this->assertSame([null, false], [$page['services'], $page['canAddService']]);
        $this->assertSame(1, $page['finance']['transactionCount'], 'what is in the books stays');
    }

    public function test_the_payments_calendar_without_invoices(): void
    {
        $acme = Counterparty::query()->create(['name' => 'Acme', 'kind' => 'vendor']);
        $other = Counterparty::query()->create(['name' => 'Other', 'kind' => 'vendor']);
        $linked = ExpectedPayment::query()->where('commitment_id', $this->commitment($acme, '120')->id)->orderBy('due_on')->firstOrFail();
        $this->bill($acme);
        $loose = $this->bill($other);
        $this->assertNotNull($linked->fresh()->invoice_id);
        $rows = function (): array {
            $page = $this->page($this->owner, 'finance.payments.index');

            return [...$page['attention'], ...$page['upcoming']];
        };
        $this->assertContains("invoice-{$loose->id}", array_column($rows(), 'key'));
        $this->assertNotNull(collect($rows())->firstWhere('id', $linked->id)['invoice']);

        $this->off(Module::Invoicing);
        $this->assertNotContains("invoice-{$loose->id}", array_column($rows(), 'key'));
        // Named, so it is clear why this payment can't be recorded here; no link.
        $row = collect($rows())->firstWhere('id', $linked->id);
        $this->assertSame([['number' => $linked->fresh()->invoice->number, 'url' => null], false], [$row['invoice'], $row['canRecord']]);
    }

    public function test_the_bank_inbox_says_nothing_of_payments_or_bills_that_are_off(): void
    {
        $acme = Counterparty::query()->create(['name' => 'Acme', 'kind' => 'vendor']);
        $payment = ExpectedPayment::query()->where('commitment_id', $this->commitment($acme, '120')->id)->orderBy('due_on')->firstOrFail();
        $import = DB::table('bank_imports')->insertGetId(['money_account_id' => $this->bank->id, 'file_name' => 's.csv', 'mapping' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $line = BankImportRow::query()->forceCreate(['bank_import_id' => $import, 'money_account_id' => $this->bank->id, 'date' => '2026-06-10', 'amount' => '-120', 'description' => 'ACME', 'status' => 'pending']);
        $payment->forceFill(['bank_import_row_id' => $line->id, 'status' => 'paid', 'paid_on' => '2026-06-10'])->save();
        $offered = fn () => $this->page($this->owner, 'finance.bank-inbox.index')['rows']['data'][0]['payment'];
        $this->assertSame('Hosting', $offered()['name']);

        $this->off(Module::Commitments);
        $this->assertNull($offered());

        // It pays a bill: still named with invoices off, or booking the line would count the cost twice.
        $bill = $this->bill($acme);
        $payment->forceFill(['invoice_id' => $bill->id])->save();
        $this->off();
        $this->assertSame(['number' => $bill->number, 'url' => route('finance.invoices.show', $bill)], $offered()['invoice']);
        $this->off(Module::Invoicing);
        $this->assertSame(['number' => $bill->number, 'url' => null], $offered()['invoice']);
    }

    public function test_the_forecast_leaves_out_commitments_and_payroll(): void
    {
        $this->engage();
        $this->commitment(null);
        $items = function (): array {
            $report = $this->page($this->owner, 'finance.forecast', ['entity' => $this->company->id, 'months' => 3])['report'];

            return [...collect($report['sections'])->mapWithKeys(fn (array $s) => [$s['key'] => count($s['items'])])->all(), 'hidden' => $report['payrollHidden'], 'costs' => $report['totals']['expenses']];
        };
        $this->assertSame(['income' => 0, 'payroll' => 1, 'recurring' => 1, 'hidden' => [], 'costs' => '3600'], $items());

        $this->off(Module::Commitments);
        $this->assertSame(['income' => 0, 'payroll' => 1, 'recurring' => 0, 'hidden' => [], 'costs' => '3000'], $items());
        // Off is not "you may not see it": nobody is told pay was left out.
        $this->off(Module::Payroll);
        $this->assertSame(['income' => 0, 'payroll' => 0, 'recurring' => 1, 'hidden' => [], 'costs' => '600'], $items());
    }

    public function test_a_budget_is_not_filled_from_pay_while_employment_is_off(): void
    {
        $this->engage();
        $version = BudgetVersion::query()->create(['year' => 2026, 'name' => 'Plan', 'status' => 'draft']);
        $fill = fn () => $this->actingAs($this->owner)->post(route('budgets.apply', $version), ['entity_id' => $this->company->id, 'action' => 'from_compensation']);

        $this->off(Module::Employment);
        $fill()->assertSessionHasErrors('action');
        $this->off();
        $fill()->assertSessionHasNoErrors();
    }

    public function test_activity_keeps_its_lines_but_not_the_links(): void
    {
        $agreement = $this->agreement();
        Audit::log('agreement_checked', $agreement, ['entity_id' => $this->company->id], $this->owner);
        $url = fn () => collect($this->page($this->owner, 'activity.index')['rows']['data'] ?? $this->page($this->owner, 'activity.index')['activities']['data'])
            ->firstWhere('event', 'agreement_checked')['subject']['url'];
        $this->assertSame(route('people.agreements.show', $agreement), $url());

        $this->off(Module::Agreements);
        $this->assertNull($url());
    }

    public function test_an_officer_is_no_company_signer_while_officers_are_off(): void
    {
        $this->engage();
        $this->anna->forceFill(['email' => 'anna@example.com'])->save();
        $dan = Person::factory()->create(['legal_name' => 'Dan Director', 'preferred_name' => null, 'email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $this->company->id, 'person_id' => $dan->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2026-01-01']);
        $form = fn () => $this->page($this->owner, 'people.agreements.create', ['person' => $this->anna->id]);
        $save = fn () => $this->actingAs($this->owner->fresh())->post(route('people.agreements.store'), [
            'entity_id' => $this->company->id, 'person_id' => $this->anna->id, 'type' => 'nda', 'title' => 'T', 'body_html' => '<p>Hi</p>', 'auto_renew' => false, 'sequential' => true,
            'signers' => [['role' => 'employee', 'person_id' => $this->anna->id, 'name' => 'A', 'email' => 'anna@example.com'], ['role' => 'company', 'person_id' => $dan->id, 'name' => 'D', 'email' => 'dan@example.com']],
        ]);
        $this->assertContains('Dan Director', array_column($form()['signatories'], 'name'));
        $this->assertCount(1, $form()['engagements']);
        $save()->assertSessionHasNoErrors();
        $this->assertSame(1, Agreement::query()->count());

        // Nobody could end his office now, so it lets him sign nothing new.
        $this->off(Module::Structure, Module::Employment);
        $this->assertNotContains('Dan Director', array_column($form()['signatories'], 'name'));
        $this->assertCount(0, $form()['engagements']);
        $save()->assertSessionHasErrors('signers.1.email');
        $this->assertSame(1, Agreement::query()->count());
    }

    public function test_the_cap_table_names_no_shareholders_while_ownership_is_off(): void
    {
        EntityOwnership::query()->create(['entity_id' => $this->company->id, 'owner_person_id' => $this->anna->id, 'percentage' => '100', 'shares' => 1000, 'effective_from' => '2026-01-01']);
        $table = fn () => $this->page($this->owner, 'equity.index', ['entity' => $this->company->id])['capTable'];
        $this->assertSame([1, 1000], [count($table()['holders']), $table()['issued']]);

        $this->off(Module::Structure);
        $this->assertSame([0, null], [count($table()['holders']), $table()['issued']]);
    }

    public function test_wallet_transfers_are_neither_shown_nor_matched_while_crypto_is_off(): void
    {
        $wallet = $this->wallet();
        $token = $wallet->tokens()->firstOrFail();
        $account = MoneyAccount::query()->findOrFail($token->money_account_id);
        $tx = WalletTransaction::query()->create(['wallet_id' => $wallet->id, 'wallet_token_id' => $token->id, 'tx_hash' => 'abc', 'log_index' => 0, 'occurred_at' => '2026-06-09 10:00:00',
            'direction' => 'out', 'from_address' => $wallet->address, 'to_address' => 'TVendor', 'amount' => '200', 'currency_code' => 'USDT']);
        $commitment = $this->commitment(null);
        $commitment->forceFill(['money_account_id' => $account->id, 'currency_code' => 'USDT'])->save();
        $payment = ExpectedPayment::query()->where('commitment_id', $commitment->id)->orderBy('due_on')->firstOrFail();
        $payment->forceFill(['currency_code' => 'USDT'])->save();
        $payroll = app(Payroll::class);
        $suggested = fn () => app(PaymentMatcher::class)->suggestions(collect([$payment->fresh()]));
        $match = fn () => $this->actingAs($this->owner->fresh())->put(route('finance.payments.match', $payment), ['kind' => 'wallet', 'id' => $tx->id]);
        $this->assertCount(1, $payroll->matchCandidates($account));
        $this->assertNotSame([], $suggested());

        $this->off(Module::Crypto);
        $this->assertCount(0, $payroll->matchCandidates($account));
        $this->assertSame([], $suggested());
        $match();
        $this->assertNull($payment->fresh()->wallet_transaction_id);
        // By its id too, past the list.
        $this->engage();
        $run = $payroll->draft($this->company, CarbonImmutable::parse('2026-05-01'), $this->owner);
        $payroll->submit($run, $this->owner);
        $payroll->approve($run->fresh(), $this->owner());
        $this->post(route('payroll.pay', $run), ['money_account_id' => $account->id, 'date' => '2026-06-10', 'items' => [['line_id' => $run->lines()->firstOrFail()->id, 'paid' => '200', 'settled' => '180']], 'rate' => '0.9', 'wallet_transaction_id' => $tx->id])
            ->assertSessionHasErrors(['wallet_transaction_id' => 'Crypto wallets are turned off.']);
        $this->assertSame('pending', $tx->fresh()->status);

        $this->off();
        $match()->assertSessionHasNoErrors();
        $this->assertSame($tx->id, $payment->fresh()->wallet_transaction_id);
    }

    public function test_a_grant_names_no_agreement_while_agreements_are_off(): void
    {
        $grant = EquityPlan::query()->create(['entity_id' => $this->company->id, 'name' => 'ESOP', 'pool_size' => 1000])
            ->grants()->create(['person_id' => $this->anna->id, 'agreement_id' => $this->agreement()->id, 'type' => 'options', 'quantity' => 480, 'grant_date' => '2026-01-01', 'vesting_start' => '2026-01-01', 'cliff_months' => 12, 'total_months' => 48, 'frequency_months' => 1]);
        $this->assertSame('NDA', $this->page($this->owner, 'equity.grants.show', $grant)['grant']['agreement']['title']);

        $this->off(Module::Agreements);
        $this->assertNull($this->page($this->owner, 'equity.grants.show', $grant)['grant']['agreement']);
    }

    public function test_a_company_kept_by_hidden_records_says_which_part_holds_them(): void
    {
        $this->engage();
        $blocker = fn () => (string) app(DeleteEntity::class)->blocker($this->company);
        $this->assertStringNotContainsString('turned off', $blocker());

        $this->off(Module::Employment);
        $this->assertStringContainsString('turned off ('.Module::Employment->label().')', $blocker());
    }
}
