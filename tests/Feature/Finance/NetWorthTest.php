<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Ledger\ChartOfAccounts;
use App\Ledger\EntryChanges;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Ledger\Reports\TrialBalance;
use App\Ledger\Rules\RuleStarters;
use App\Ledger\Things;
use App\Models\AccountingPeriod;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\User;
use App\Notifications\ExpenseAwaitingApproval;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

class NetWorthTest extends LedgerTestCase
{
    private Entity $home;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 12:00:00');
        $this->home = $this->entity('HOME');
        $this->owner = $this->owner();
        $this->actingAs($this->owner);
    }

    /** @param  array<string, mixed>  $data */
    private function state(array $data, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner)->post(route('finance.reports.net-worth.store'), ['entity_id' => $this->home->id, 'date' => '2026-06-15', ...$data]);
    }

    private function add(string $name, string $code, string $amount, string $date = '2026-06-15'): GlAccount
    {
        $this->state(['kind_id' => $this->account($this->home, $code)->id, 'name' => $name, 'amount' => $amount, 'date' => $date])->assertSessionHasNoErrors();

        return GlAccount::query()->where('entity_id', $this->home->id)->where('name', $name)->sole();
    }

    /** @param  array<string, mixed>  $query */
    private function report(array $query = []): array
    {
        return $this->actingAs($this->owner)->get(route('finance.reports.net-worth', ['entity' => $this->home->id, ...$query]))->assertOk()->inertiaProps('report');
    }

    private function value(GlAccount $thing, string $on = '2026-06-15'): string
    {
        return (string) (Things::values([$thing->id], CarbonImmutable::parse($on))[$thing->id] ?? BigDecimal::zero())->strippedOfTrailingZeros();
    }

    /** Debit $debit, credit $credit, in the books' currency unless said otherwise. */
    private function book(Entity $entity, string $date, GlAccount $debit, GlAccount $credit, string $amount, string $currency = 'EUR', string $rate = '1'): JournalEntry
    {
        $line = fn (GlAccount $a, bool $side) => new LineInput($a, $side, $currency, BigDecimal::of($amount), BigDecimal::of($rate));
        $ledger = app(Ledger::class);

        return $ledger->post($ledger->createDraft($entity, CarbonImmutable::parse($date), 'Test', JournalType::Manual, [$line($debit, true), $line($credit, false)], null), null);
    }

    /** The other side of an entry's line on $thing. */
    private function against(JournalEntry $entry, GlAccount $thing): ?string
    {
        return $entry->lines()->with('account')->where('gl_account_id', '!=', $thing->id)->sole()->account->system_key;
    }

    public function test_a_first_value_is_a_starting_balance_and_a_later_one_a_change(): void
    {
        $flat = $this->add('Flat', '1800', '300000', '2026-03-10');
        $mortgage = $this->add('Mortgage', '2500', '200000', '2026-03-10');
        $this->assertSame($this->account($this->home, '1800')->id, $flat->parent_id);
        $this->assertSame(['opening_balance', 'opening_balance'], JournalEntry::query()->orderBy('id')->get()->map(fn ($e, $i) => $this->against($e, [$flat, $mortgage][$i]))->all());

        $this->state(['account_id' => $flat->id, 'amount' => '310000.50'])->assertSessionHasNoErrors();
        $entry = JournalEntry::query()->latest('id')->first();
        $this->assertSame(JournalType::Value, $entry->type);
        $this->assertTrue($entry->isPosted());
        $this->assertSame('value_change', $this->against($entry, $flat));
        $this->assertSame('New value of Flat: 310000.5 EUR', $entry->description);
        $line = $entry->lines()->where('gl_account_id', $flat->id)->sole();
        $this->assertSame('10000.5', (string) BigDecimal::of($line->debit)->strippedOfTrailingZeros());

        // Less owed is a debit on the loan, a gain.
        $this->state(['account_id' => $mortgage->id, 'amount' => '199000'])->assertSessionHasNoErrors();
        $line = JournalEntry::query()->latest('id')->first()->lines()->where('gl_account_id', $mortgage->id)->sole();
        $this->assertSame('1000', (string) BigDecimal::of($line->debit)->strippedOfTrailingZeros());

        $this->assertSame('310000.5', $this->value($flat));
        $this->assertSame('300000', $this->value($flat, '2026-06-14'));
        $this->assertSame('199000', $this->value($mortgage));

        $now = collect($this->report()['months'])->last();
        $this->assertSame(['310000.5', '199000', '111000.5', '11000.5'], [$now['owned'], $now['owed'], $now['net'], $now['change']]);
    }

    public function test_sold_is_zero_and_drops_out_of_the_list(): void
    {
        $car = $this->add('Car', '1800', '9000', '2026-05-01');
        $this->state(['account_id' => $car->id, 'amount' => '0'])->assertSessionHasNoErrors();

        $report = $this->report();
        $this->assertSame([], $report['items']);
        $this->assertSame('9000', collect($report['months'])->firstWhere('month', '2026-05')['net']);
        $this->assertSame('0', collect($report['months'])->last()['net']);
    }

    public function test_what_was_booked_before_its_first_value_can_be_a_starting_balance_or_a_change(): void
    {
        $bank = $this->moneyAccount($this->home);
        $loans = $this->account($this->home, '2500');
        $mortgage = ChartOfAccounts::createChild($loans, 'Mortgage');
        // Paid off before anyone said how much was owed.
        $this->book($this->home, '2026-04-01', $mortgage, $bank->glAccount, '500');

        $form = $this->get(route('finance.reports.net-worth', ['entity' => $this->home->id]))->inertiaProps('form');
        $thing = collect($form['things'])->firstWhere('id', $mortgage->id);
        $this->assertTrue($thing['askStart']);
        $this->assertSame('-500', $thing['value']);

        $this->state(['account_id' => $mortgage->id, 'amount' => '100000', 'start' => true])->assertSessionHasNoErrors();
        $this->assertSame('opening_balance', $this->against(JournalEntry::query()->latest('id')->first(), $mortgage));
        $this->assertSame('100000', $this->value($mortgage));
        $form = $this->get(route('finance.reports.net-worth', ['entity' => $this->home->id]))->inertiaProps('form');
        $this->assertFalse(collect($form['things'])->firstWhere('id', $mortgage->id)['askStart']);

        // Bought through the bank: a lower value is a loss unless said otherwise.
        $car = ChartOfAccounts::createChild($this->account($this->home, '1800'), 'Car');
        $this->book($this->home, '2026-05-01', $car, $bank->glAccount, '9000');
        $this->state(['account_id' => $car->id, 'amount' => '8000'])->assertSessionHasNoErrors();
        $this->assertSame('value_change', $this->against(JournalEntry::query()->latest('id')->first(), $car));
    }

    public function test_a_value_in_another_currency_is_converted_at_the_rate_of_the_day_or_the_one_given(): void
    {
        $this->rate('USD', '0.9', '2026-06-14');
        $kind = $this->account($this->home, '1900');
        $this->state(['kind_id' => $kind->id, 'name' => 'Shares', 'amount' => '1000', 'currency' => 'USD'])->assertSessionHasNoErrors();
        $shares = GlAccount::query()->where('name', 'Shares')->sole();
        $this->assertSame('900', $this->value($shares));
        $this->assertSame(['1000', 'USD'], [JournalEntry::query()->sole()->meta['value'], JournalEntry::query()->sole()->meta['currency']]);

        $this->state(['account_id' => $shares->id, 'amount' => '1000', 'currency' => 'USD', 'rate' => '0.95'])->assertSessionHasNoErrors();
        $this->assertSame('950', $this->value($shares));

        $this->state(['account_id' => $shares->id, 'amount' => '10', 'currency' => 'UAH'])->assertSessionHasErrors(['rate', 'missing_rate']);
    }

    public function test_it_refuses_what_makes_no_sense(): void
    {
        $flat = $this->add('Flat', '1800', '300000', '2026-03-10');
        $count = JournalEntry::query()->count();
        $kind = $this->account($this->home, '1800')->id;

        $this->state(['account_id' => $flat->id, 'amount' => '300000'])->assertSessionHasErrors('amount');
        $this->state(['account_id' => $flat->id, 'amount' => '-1'])->assertSessionHasErrors('amount');
        $this->state(['account_id' => $flat->id, 'amount' => '1,000'])->assertSessionHasErrors('amount');
        $this->state(['account_id' => $flat->id, 'amount' => '1', 'date' => '2026-06-16'])->assertSessionHasErrors('date');
        $this->state(['amount' => '1'])->assertSessionHasErrors(['kind_id', 'name']);
        $this->state(['kind_id' => $kind, 'name' => 'FLAT', 'amount' => '1'])->assertSessionHasErrors('name');
        // A new thing worth nothing isn't left behind.
        $this->state(['kind_id' => $kind, 'name' => 'Boat', 'amount' => '0'])->assertSessionHasErrors('amount');
        $this->assertFalse(GlAccount::query()->where('name', 'Boat')->exists());

        $this->assertSame($count, JournalEntry::query()->count());
    }

    public function test_accounts_the_engine_books_to_are_not_things(): void
    {
        $bank = $this->moneyAccount($this->home);
        $other = $this->entity('OTHER');
        $theirs = ChartOfAccounts::createChild($this->account($other, '1800'), 'Their car');
        $ic = ChartOfAccounts::intercompany($this->home, $other, true);
        $refused = [$bank->gl_account_id, $theirs->id, $ic->id, $this->account($this->home, '1300')->id, $this->account($this->home, '2310')->id, $this->account($this->home, '3100')->id, $this->account($this->home, '6400')->id,
            // A kind with nothing booked to it directly.
            $this->account($this->home, '1800')->id];
        foreach ($refused as $id) {
            $this->state(['account_id' => $id, 'amount' => '5'])->assertSessionHasErrors('account_id');
        }
        foreach ([$this->account($this->home, '1100')->id, $this->account($this->home, '1000')->id, $this->account($this->home, '1300')->id, $this->account($this->home, '6000')->id, $this->account($other, '1800')->id] as $id) {
            $this->state(['kind_id' => $id, 'name' => 'X', 'amount' => '5'])->assertSessionHasErrors('kind_id');
        }
        $this->assertSame(0, JournalEntry::query()->count());

        $form = $this->get(route('finance.reports.net-worth', ['entity' => $this->home->id]))->inertiaProps('form');
        $this->assertSame([], $form['things']);
        $this->assertSame(['Prepayments', 'Loans receivable', 'Fixed assets', 'Other assets', 'Loans payable', 'Loans from shareholders', 'Other liabilities'], array_column($form['kinds'], 'name'));
    }

    public function test_an_earlier_day_than_the_last_update_is_refused_until_that_one_is_reversed(): void
    {
        $flat = $this->add('Flat', '1800', '300000', '2026-03-10');
        $this->state(['account_id' => $flat->id, 'amount' => '320000', 'date' => '2026-05-10'])->assertSessionHasNoErrors();
        $may = JournalEntry::query()->latest('id')->first();

        $this->state(['account_id' => $flat->id, 'amount' => '310000', 'date' => '2026-04-10'])->assertSessionHasErrors('date');
        // The same day again corrects it.
        $this->state(['account_id' => $flat->id, 'amount' => '321000', 'date' => '2026-05-10'])->assertSessionHasNoErrors();
        $this->assertSame('321000', $this->value($flat));

        $corrected = JournalEntry::query()->latest('id')->first();
        $undo = fn (JournalEntry $e, array $data = []) => $this->post(route('finance.transactions.reverse', $e), ['reason' => 'Typo', ...$data]);
        // Newest first, and on its own day: in between both amounts would stand.
        $undo($may)->assertSessionHasErrors('date');
        $undo($corrected, ['date' => '2026-06-15'])->assertSessionHasErrors('date');
        $undo($corrected)->assertSessionHasNoErrors();
        $this->assertSame('320000', $this->value($flat));
        $undo($may, ['date' => '2026-05-10'])->assertSessionHasNoErrors();
        $this->assertSame('300000', $this->value($flat));
        $this->assertSame('300000', $this->value($flat, '2026-05-10'));
        $this->state(['account_id' => $flat->id, 'amount' => '310000', 'date' => '2026-04-10'])->assertSessionHasNoErrors();
        $this->assertSame('310000', $this->value($flat));
    }

    public function test_a_closed_month_stays_closed(): void
    {
        AccountingPeriod::query()->create(['entity_id' => $this->home->id, 'month' => '2026-05-01'])->forceFill(['locked_at' => now()])->save();
        $this->state(['kind_id' => $this->account($this->home, '1800')->id, 'name' => 'Flat', 'amount' => '5', 'date' => '2026-05-20'])->assertSessionHasErrors('date');
        $this->assertFalse(GlAccount::query()->where('name', 'Flat')->exists());
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_a_loss_above_the_approval_limit_waits_for_someone_else(): void
    {
        Notification::fake();
        $flat = $this->add('Flat', '1800', '300000', '2026-03-10');
        $this->home->update(['expense_approval_threshold' => '1000']);
        $finance = $this->userWithRole(SystemRole::Finance);

        // A gain isn't a cost.
        $this->state(['account_id' => $flat->id, 'amount' => '305000'], $finance)->assertSessionHasNoErrors();
        $this->assertSame('305000', $this->value($flat));

        $this->state(['account_id' => $flat->id, 'amount' => '290000'], $finance)->assertSessionHasNoErrors();
        $draft = JournalEntry::query()->latest('id')->first();
        $this->assertFalse($draft->isPosted());
        $this->assertSame('305000', $this->value($flat));
        Notification::assertSentTo($this->owner, ExpenseAwaitingApproval::class);

        // Another one on top of it would count the difference twice.
        $this->state(['account_id' => $flat->id, 'amount' => '289000'], $finance)->assertSessionHasErrors('account_id');

        // It has no form to edit: delete it and state the value again.
        $this->actingAs($finance)->get(route('finance.transactions.show', $draft))->assertInertia(fn ($p) => $p->where('can.edit', false)->where('can.post', false)->where('can.delete', true));
        $this->actingAs($finance)->get(route('finance.drafts.index'))->assertInertia(fn ($p) => $p->where('entries.data.0.can.edit', false));
        $this->actingAs($finance)->get(route('finance.transactions.edit', $draft))->assertNotFound();
        $this->actingAs($finance)->post(route('finance.transactions.post', $draft))->assertSessionHasErrors('post');

        $this->actingAs($this->owner)->post(route('finance.transactions.post', $draft))->assertSessionHasNoErrors();
        $this->assertSame('290000', $this->value($flat));
        $this->assertFalse(RuleStarters::canStartFrom($draft->fresh('lines.account')));
    }

    public function test_a_waiting_update_is_refused_once_something_else_was_booked(): void
    {
        Notification::fake();
        $flat = $this->add('Flat', '1800', '300000', '2026-03-10');
        $this->home->update(['expense_approval_threshold' => '1000']);
        $finance = $this->userWithRole(SystemRole::Finance);
        $this->state(['account_id' => $flat->id, 'amount' => '290000'], $finance)->assertSessionHasNoErrors();
        $draft = JournalEntry::query()->latest('id')->first();
        $this->book($this->home, '2026-06-10', $flat, $this->moneyAccount($this->home)->glAccount, '5000');

        $this->actingAs($this->owner)->post(route('finance.transactions.post', $draft))->assertSessionHasErrors('post');
        $this->assertFalse($draft->fresh()->isPosted());
        $this->assertSame('305000', $this->value($flat));
    }

    public function test_calling_a_loss_a_starting_balance_does_not_get_around_the_approval_limit(): void
    {
        Notification::fake();
        $this->home->update(['expense_approval_threshold' => '1000']);
        $finance = $this->userWithRole(SystemRole::Finance);
        // The first value of something new needs nobody, a debt included.
        $this->state(['kind_id' => $this->account($this->home, '2500')->id, 'name' => 'Mortgage', 'amount' => '200000'], $finance)->assertSessionHasNoErrors();
        $mortgage = GlAccount::query()->where('name', 'Mortgage')->sole();
        $this->assertSame('200000', $this->value($mortgage));
        // Nor does calling it a change book a loss nobody saw.
        $this->state(['kind_id' => $this->account($this->home, '2500')->id, 'name' => 'Loan', 'amount' => '30000', 'start' => false], $finance)->assertSessionHasNoErrors();
        $this->assertSame('opening_balance', $this->against(JournalEntry::query()->latest('id')->first(), GlAccount::query()->where('name', 'Loan')->sole()));

        $this->state(['account_id' => $mortgage->id, 'amount' => '250000', 'start' => true], $finance)->assertSessionHasErrors('start');

        // Bought through the bank, never stated: the form offers the choice.
        $car = ChartOfAccounts::createChild($this->account($this->home, '1800'), 'Car');
        $this->book($this->home, '2026-05-01', $car, $this->moneyAccount($this->home)->glAccount, '9000');
        $this->state(['account_id' => $car->id, 'amount' => '500', 'start' => true], $finance)->assertSessionHasNoErrors();
        $this->assertFalse(JournalEntry::query()->latest('id')->first()->isPosted());
        $this->assertSame('9000', $this->value($car));
        // More owed is a loss too.
        $this->state(['account_id' => $mortgage->id, 'amount' => '202000'], $finance)->assertSessionHasNoErrors();
        $this->assertFalse(JournalEntry::query()->latest('id')->first()->isPosted());
    }

    public function test_a_mistyped_first_value_can_be_entered_again_as_the_first(): void
    {
        $this->home->update(['expense_approval_threshold' => '1000']);
        $mortgage = $this->add('Mortgage', '2500', '20000', '2026-06-10');
        $typo = JournalEntry::query()->sole();
        $this->post(route('finance.transactions.reverse', $typo), ['reason' => 'Typo'])->assertSessionHasNoErrors();
        $form = $this->get(route('finance.reports.net-worth', ['entity' => $this->home->id]))->inertiaProps('form');
        $this->assertFalse(collect($form['things'])->firstWhere('id', $mortgage->id)['askStart']);

        $this->state(['account_id' => $mortgage->id, 'amount' => '200000', 'date' => '2026-06-10'])->assertSessionHasNoErrors();
        $entry = JournalEntry::query()->latest('id')->first();
        $this->assertTrue($entry->isPosted());
        $this->assertSame('opening_balance', $this->against($entry, $mortgage));
        $this->assertSame('200000', $this->value($mortgage));
    }

    public function test_an_update_in_a_closed_month_can_not_be_reversed_and_says_what_to_do(): void
    {
        $this->add('Flat', '1800', '300000', '2026-03-10');
        $entry = JournalEntry::query()->sole();
        AccountingPeriod::query()->create(['entity_id' => $this->home->id, 'month' => '2026-03-01'])->forceFill(['locked_at' => now()])->save();
        $this->post(route('finance.transactions.reverse', $entry), ['reason' => 'Typo'])
            ->assertSessionHasErrors(['date' => 'The month of this update is closed, so it stays. Enter the right value on a later day instead.']);
    }

    public function test_it_says_when_a_late_statement_changed_a_stated_value(): void
    {
        $mortgage = $this->add('Mortgage', '2500', '200000', '2026-06-10');
        $bank = $this->moneyAccount($this->home)->glAccount;
        $flag = fn () => collect($this->report()['items'])->firstWhere('accountId', $mortgage->id)['changedSince'];

        $this->book($this->home, '2026-06-12', $mortgage, $bank, '500');
        $this->assertFalse($flag());
        $this->book($this->home, '2026-06-01', $mortgage, $bank, '500');
        $this->assertTrue($flag());
        $this->state(['account_id' => $mortgage->id, 'amount' => '199000', 'date' => '2026-06-12'])->assertSessionHasErrors('amount');
        $this->state(['account_id' => $mortgage->id, 'amount' => '199500', 'date' => '2026-06-12'])->assertSessionHasNoErrors();
        $this->assertFalse($flag());
    }

    public function test_reading_needs_finance_view_and_stating_a_value_finance_post_in_that_company(): void
    {
        $flat = $this->add('Flat', '1800', '300000');
        $other = $this->entity('OTHER');
        $count = JournalEntry::query()->count();

        $auditor = $this->userWithRole(SystemRole::Auditor);
        $this->actingAs($auditor)->get(route('finance.reports.net-worth', ['entity' => $this->home->id]))->assertOk()->assertInertia(fn ($p) => $p->where('form', null)->has('report.items', 1));
        $this->state(['account_id' => $flat->id, 'amount' => '1'], $auditor)->assertForbidden();

        $elsewhere = $this->userWithRole(SystemRole::Finance, $other);
        $this->actingAs($elsewhere)->get(route('finance.reports.net-worth', ['entity' => $this->home->id]))->assertForbidden();
        $this->state(['account_id' => $flat->id, 'amount' => '1'], $elsewhere)->assertForbidden();
        // Their own company doesn't open the door to an account of another one.
        $this->actingAs($elsewhere)->post(route('finance.reports.net-worth.store'), ['entity_id' => $other->id, 'account_id' => $flat->id, 'date' => '2026-06-15', 'amount' => '1'])->assertSessionHasErrors('account_id');
        $this->actingAs($elsewhere)->get(route('finance.reports.net-worth', ['entity' => 'all']))->assertOk()->assertInertia(fn ($p) => $p->where('filters.entity', $other->id)->has('form.entities', 1));

        $this->actingAs(User::factory()->create())->get(route('finance.reports.net-worth'))->assertForbidden();
        $this->assertSame($count, JournalEntry::query()->count());
    }

    public function test_stating_a_value_brings_no_money_in(): void
    {
        $bank = $this->moneyAccount($this->home);
        $this->book($this->home, '2026-04-01', $bank->glAccount, $this->account($this->home, '2550'), '700');
        $flat = $this->add('Flat', '1800', '300000', '2026-03-10');
        $this->add('Mortgage', '2500', '200000', '2026-03-10');
        $this->state(['account_id' => $flat->id, 'amount' => '250000', 'date' => '2026-05-10'])->assertSessionHasNoErrors();
        app(EntryChanges::class)->reverse(JournalEntry::query()->latest('id')->first(), null, $this->owner);

        $funding = $this->get(route('finance.reports.funding', ['entity' => $this->home->id, 'to' => '2026-06-15']))->assertOk()->inertiaProps('report');
        $this->assertSame(['700', '0', '0', '0'], [$funding['funding'], $funding['groups']['opening']['total'], $funding['spent'], $funding['burn']]);

        // The P&L does show what the value did, on the line of exchange differences.
        $this->assertSame(
            $this->account($this->home, '7100')->pnl_line_id,
            $this->account($this->home, '7600')->pnl_line_id,
        );
        $this->assertNotNull($this->account($this->home, '7600')->pnl_line_id);
    }

    /** Assets minus liabilities of the trial balance on a day, in the books' currency. */
    private function trialBalance(Entity $entity, string $day): BigDecimal
    {
        $net = BigDecimal::zero();
        foreach (app(TrialBalance::class)->build($entity, CarbonImmutable::parse($day))['rows'] as $r) {
            if (in_array($r['type'], ['asset', 'liability'], true)) {
                $net = $net->plus($r['balanceDebit'])->minus($r['balanceCredit']);
            }
        }

        return $net;
    }

    public function test_it_equals_the_trial_balance_in_every_month_and_currency(): void
    {
        $usd = $this->entity('USCO', 'USD');
        foreach (['2026-02-28' => '0.92', '2026-03-31' => '0.9', '2026-04-30' => '0.88', '2026-05-31' => '0.95', '2026-06-15' => '0.97'] as $day => $rate) {
            $this->rate('USD', $rate, $day);
        }
        foreach ([$this->home, $usd] as $n => $e) {
            $currency = $e->functional_currency;
            $bank = $this->moneyAccount($e, $currency)->glAccount;
            $owes = $this->moneyAccount($e, $currency, MoneyAccountType::Personal, 'Owed')->glAccount;
            $equity = $this->account($e, '3150');
            $this->book($e, '2026-03-02', $bank, $equity, (string) (1000 + $n), $currency);
            $this->book($e, '2026-03-20', $this->account($e, '6400'), $owes, '120.33', $currency);
            $this->book($e, '2026-04-30', $this->account($e, '6400'), $bank, '1700.10', $currency);
            $this->book($e, '2026-05-01', $this->account($e, '1300'), $this->account($e, '4100'), '410', $currency);
            $this->book($e, '2026-05-31', $this->account($e, '1800'), $this->account($e, '2500'), '9000', $currency);
            $this->book($e, '2026-06-20', $bank, $equity, '55555', $currency); // not yet
        }
        $this->actingAs($this->owner);

        $days = ['2026-02' => '2026-02-28', '2026-03' => '2026-03-31', '2026-04' => '2026-04-30', '2026-05' => '2026-05-31', '2026-06' => '2026-06-15'];
        $rates = ['2026-02' => '0.92', '2026-03' => '0.9', '2026-04' => '0.88', '2026-05' => '0.95', '2026-06' => '0.97'];
        foreach ([$this->home, $usd] as $e) {
            $months = collect($this->report(['entity' => $e->id])['months'])->keyBy('month');
            foreach ($days as $month => $day) {
                $tb = $this->trialBalance($e, $day);
                $this->assertTrue($tb->isEqualTo($months[$month]['net']), "{$e->code} {$month}: {$tb} / {$months[$month]['net']}");
                $this->assertSame('0', $months[$month]['rates']);
            }
        }
        // The overdrawn bank counts as owed.
        $items = collect($this->report()['items']);
        $this->assertSame(['owed', '700.1'], [$items->firstWhere('name', 'Bank')['side'], $items->firstWhere('name', 'Bank')['value']]);

        // Together, in euros, at the rate of each day (a cent per account of rounding).
        $all = collect($this->report(['entity' => 'all'])['months'])->keyBy('month');
        foreach ($days as $month => $day) {
            $expected = $this->trialBalance($this->home, $day)->plus($this->trialBalance($usd, $day)->multipliedBy($rates[$month]));
            $this->assertTrue($expected->minus($all[$month]['net'])->abs()->isLessThan('0.06'), "{$month}: {$expected} / {$all[$month]['net']}");
            $this->assertSame('0', $all[$month]['rates']);
        }
    }

    public function test_foreign_money_counts_at_the_rate_of_the_day_and_the_difference_to_the_books_is_shown(): void
    {
        $this->rate('USD', '0.9', '2026-05-31');
        $this->rate('USD', '0.8', '2026-06-14');
        $bank = $this->moneyAccount($this->home, 'USD');
        // 1 000 USD came in at 0.95.
        $this->book($this->home, '2026-05-10', $bank->glAccount, $this->account($this->home, '3150'), '1000', 'USD', '0.95');

        $report = $this->report();
        $may = collect($report['months'])->firstWhere('month', '2026-05');
        $june = collect($report['months'])->last();
        $this->assertSame(['900', '950', '-50'], [$may['net'], $may['books'], $may['rates']]);
        $this->assertSame(['800', '950', '-150', '-100'], [$june['net'], $june['books'], $june['rates'], $june['change']]);
        $this->assertSame(['1000', 'USD', '800'], [$report['items'][0]['native'], $report['items'][0]['currency'], $report['items'][0]['value']]);

        // No rate for a month: said so, not counted as nothing.
        $this->book($this->home, '2026-04-10', $bank->glAccount, $this->account($this->home, '3150'), '10', 'USD', '0.95');
        $report = $this->report();
        $april = collect($report['months'])->firstWhere('month', '2026-04');
        $this->assertFalse($april['complete']);
        $this->assertNull($april['rates']);
        $this->assertNull(collect($report['months'])->firstWhere('month', '2026-05')['change']);
        $this->assertSame(['USD/EUR 2026-04-30'], $report['missingRates']);
    }

    public function test_between_our_companies_it_cancels_out_only_in_the_holding(): void
    {
        $other = $this->entity('OTHER');
        $this->book($this->home, '2026-06-01', ChartOfAccounts::intercompany($this->home, $other, true), $this->account($this->home, '3150'), '400');
        $this->book($other, '2026-06-01', $this->account($other, '3150'), ChartOfAccounts::intercompany($other, $this->home, false), '400');

        $this->assertSame('400', collect($this->report()['months'])->last()['net']);
        $this->assertSame('-400', collect($this->report(['entity' => $other->id])['months'])->last()['net']);
        $all = $this->report(['entity' => 'all']);
        $this->assertSame(['0', '0'], [collect($all['months'])->last()['owned'], collect($all['months'])->last()['owed']]);
        $this->assertSame([], $all['items']);
    }

    public function test_periods_and_csv(): void
    {
        $this->add('Flat', '1800', '300000', '2026-03-10');
        $this->assertCount(12, $this->report()['months']);
        $this->assertCount(60, $this->report(['months' => 60])['months']);
        $this->assertCount(12, $this->report(['months' => 7])['months']);
        $this->assertSame('2025-07', $this->report()['months'][0]['month']);
        $this->assertSame('2026-06-15', $this->report()['asOf']);
        $this->assertSame('2026-03-10', $this->report()['items'][0]['updatedOn']);

        $csv = $this->get(route('finance.reports.net-worth', ['entity' => $this->home->id, 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('2026-06,300000,0,300000', $csv);
        $this->assertStringContainsString('Flat', $csv);
    }

    public function test_companies_with_a_chart_get_the_account_even_when_its_code_is_taken(): void
    {
        $taken = $this->entity('TAKEN');
        GlAccount::query()->where('system_key', 'value_change')->delete();
        GlAccount::query()->create(['entity_id' => $taken->id, 'code' => '7600', 'name' => 'Mine', 'type' => 'expense']);

        $migration = require database_path('migrations/2027_01_11_100000_add_value_change_account.php');
        $migration->up();
        $migration->up(); // once

        $rows = GlAccount::query()->where('system_key', 'value_change')->get()->keyBy('entity_id');
        $this->assertCount(2, $rows);
        $this->assertSame('7600', $rows[$this->home->id]->code);
        $this->assertSame('7601', $rows[$taken->id]->code);
        $this->assertSame($this->account($this->home, '7000')->id, $rows[$this->home->id]->parent_id);
        $this->assertNotNull($rows[$this->home->id]->pnl_line_id);
        $this->assertSame(0, DB::table('gl_accounts')->where('system_key', 'value_change')->where('is_postable', false)->count());
    }
}
