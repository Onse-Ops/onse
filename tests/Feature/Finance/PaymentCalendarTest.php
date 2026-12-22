<?php

namespace Tests\Feature\Finance;

use App\Audit\ActivityRecord;
use App\Enums\JournalType;
use App\Ledger\Ledger;
use App\Ledger\Operations\RecordCashflow;
use App\Models\Commitment;
use App\Models\Entity;
use App\Models\ExpectedPayment;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;

/** Expected payments: laid out from commitments, judged by what the bank data can tell, answered by people. */
class PaymentCalendarTest extends LedgerTestCase
{
    private Entity $hold;

    private MoneyAccount $bank;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-10 09:00'));
        $this->hold = $this->entity();
        $this->bank = $this->moneyAccount($this->hold);
        $this->owner = $this->owner();
        $this->actingAs($this->owner);
    }

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        $income = ($over['type'] ?? 'expense') === 'income';

        return [
            'entity_id' => $this->hold->id, 'type' => 'expense', 'description' => 'Hosting', 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->hold, $income ? '4200' : '6400')->id, 'amount' => '100', 'every_months' => 1, 'next_date' => '2026-06-12',
            'payment_method' => 'card', 'responsible_ids' => [$this->owner->id], ...$over,
        ];
    }

    private function commitment(array $over = []): Commitment
    {
        $this->post(route('finance.commitments.store'), $this->payload($over))->assertSessionHasNoErrors();

        return Commitment::query()->latest('id')->firstOrFail();
    }

    /** @return list<string> */
    private function dates(Commitment $c, string $status = 'open'): array
    {
        return ExpectedPayment::query()->where('commitment_id', $c->id)->where('status', $status)->orderBy('due_on')->get()
            ->map(fn (ExpectedPayment $p) => $p->due_on->toDateString())->all();
    }

    private function first(Commitment $c): ExpectedPayment
    {
        return ExpectedPayment::query()->where('commitment_id', $c->id)->orderBy('due_on')->firstOrFail();
    }

    private function bankDataUpTo(string $date): void
    {
        $this->post(route('finance.bank-inbox.store'), [
            'money_account_id' => $this->bank->id, 'file' => UploadedFile::fake()->createWithContent('s.csv', "Date;Amount;Text\n{$date};-1.00;Coffee\n"),
            'mapping' => ['delimiter' => ';', 'has_header' => true, 'date' => 0, 'date_format' => 'Y-m-d', 'amount' => 1, 'description' => 2, 'decimal' => '.'],
        ])->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function calendar(): array
    {
        return $this->get(route('finance.payments.index'))->assertOk()->inertiaProps();
    }

    /** @return iterable<string, array{string, string, string|null, string}> */
    public static function states(): iterable
    {
        // due on 12 June, 3 days of grace: they may block from the 15th.
        yield 'before' => ['expense', '2026-06-11', null, 'upcoming'];
        yield 'on the day' => ['expense', '2026-06-12', null, 'due'];
        yield 'nothing imported' => ['expense', '2026-06-13', null, 'unconfirmed'];
        yield 'data stops on the day itself' => ['expense', '2026-06-13', '2026-06-12', 'unconfirmed'];
        yield 'data reaches past it' => ['expense', '2026-06-14', '2026-06-13', 'overdue'];
        yield 'grace over without data' => ['expense', '2026-06-15', '2026-06-01', 'at_risk'];
        yield 'grace over with data' => ['expense', '2026-06-15', '2026-06-14', 'at_risk'];
        yield 'a client has its days' => ['income', '2026-06-14', '2026-06-13', 'unconfirmed'];
        yield 'a late client' => ['income', '2026-06-16', '2026-06-15', 'overdue'];
        yield 'money in is never blocked' => ['income', '2026-06-20', null, 'unconfirmed'];
    }

    #[DataProvider('states')]
    public function test_what_an_unanswered_payment_means(string $type, string $today, ?string $dataUntil, string $state): void
    {
        $c = $this->commitment(['type' => $type]);
        $this->travelTo(CarbonImmutable::parse("$today 09:00"));
        if ($dataUntil !== null) {
            $this->bankDataUpTo($dataUntil);
        }

        $page = $this->calendar();
        $row = collect([...$page['attention'], ...$page['upcoming']])->firstWhere('id', $this->first($c)->id);
        $this->assertSame($state, $row['state']);
        $this->assertSame($type === 'expense' ? '2026-06-15' : null, $row['blockedOn']);
        $this->assertSame(in_array($state, ['unconfirmed', 'overdue', 'at_risk'], true), collect($page['attention'])->contains('id', $row['id']));
    }

    public function test_dates_are_laid_out_and_follow_the_commitment(): void
    {
        $c = $this->commitment();
        $this->assertSame(['2026-06-12', '2026-07-12'], $this->dates($c));

        // A new amount and a new date reach only what is still ahead.
        $this->travelTo(CarbonImmutable::parse('2026-06-14 09:00'));
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame(['2026-06-12', '2026-07-12', '2026-08-12'], $this->dates($c));
        $this->put(route('finance.commitments.update', $c), $this->payload(['amount' => '120', 'next_date' => '2026-07-20']))->assertSessionHasNoErrors();
        $this->assertSame(['2026-06-12', '2026-07-20'], $this->dates($c));
        $this->assertSame(['100', '120'], ExpectedPayment::query()->orderBy('due_on')->get()->map(fn ($p) => (string) (int) $p->amount)->all());

        // Paused: nothing ahead, but the missed one still needs an answer.
        $this->put(route('finance.commitments.update', $c), $this->payload(['next_date' => '2026-07-20', 'is_active' => false]))->assertSessionHasNoErrors();
        $this->assertSame(['2026-06-12'], $this->dates($c));
    }

    public function test_todays_payment_stays_once_the_daily_run_moved_on(): void
    {
        $c = $this->commitment(['creates_drafts' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-06-12 09:00'));
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame('2026-07-12', $c->fresh()->next_date->toDateString());
        $this->artisan('commitments:run')->assertSuccessful();
        $this->put(route('finance.commitments.update', $c), $this->payload(['creates_drafts' => true, 'next_date' => '2026-07-20']))->assertSessionHasNoErrors();
        $this->assertSame(['2026-06-12', '2026-07-20'], $this->dates($c));

        // A date it still stood at goes with the correction.
        $wrong = $this->commitment(['next_date' => '2026-06-12']);
        $this->put(route('finance.commitments.update', $wrong), $this->payload(['next_date' => '2026-07-01']))->assertSessionHasNoErrors();
        $this->assertSame(['2026-07-01', '2026-08-01'], $this->dates($wrong));
    }

    public function test_one_that_cannot_be_laid_out_does_not_stop_the_daily_run(): void
    {
        $bad = $this->commitment();
        $good = $this->commitment(['description' => 'Rent', 'creates_drafts' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-06-13 09:00'));
        Exceptions::fake();
        ExpectedPayment::creating(fn (ExpectedPayment $p) => $p->commitment_id === $bad->id ? throw new \RuntimeException('no') : null);

        $this->artisan('commitments:run')->assertSuccessful();
        Exceptions::assertReported(\RuntimeException::class);
        $this->assertSame(['2026-06-12', '2026-07-12', '2026-08-12'], $this->dates($good));
        $this->assertNotNull($good->fresh()->last_entry_id);
    }

    public function test_undoing_does_not_bring_back_a_date_the_commitment_no_longer_has(): void
    {
        $c = $this->commitment();
        $p = $this->first($c);
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-10'])->assertSessionHasNoErrors();
        $this->put(route('finance.commitments.update', $c), $this->payload(['is_active' => false]))->assertSessionHasNoErrors();
        $this->put(route('finance.payments.reopen', $p))->assertSessionHasNoErrors();
        $this->assertSame([], $this->dates($c));
    }

    public function test_a_bank_line_dated_ahead_is_not_data_up_to_then(): void
    {
        $c = $this->commitment();
        $this->travelTo(CarbonImmutable::parse('2026-06-13 09:00'));
        $this->bankDataUpTo('2026-06-20');
        $row = collect($this->calendar()['attention'])->firstWhere('id', $this->first($c)->id);
        $this->assertSame(['unconfirmed', null], [$row['state'], $row['dataUntil']]);
    }

    public function test_an_old_first_date_does_not_dig_up_years(): void
    {
        $this->assertSame(['2026-05-15', '2026-06-15', '2026-07-15'], $this->dates($this->commitment(['next_date' => '2024-01-15'])));
    }

    public function test_paying_skipping_and_undoing(): void
    {
        $c = $this->commitment();
        $p = $this->first($c);
        $this->travelTo(CarbonImmutable::parse('2026-06-14 09:00'));

        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-20'])->assertSessionHasErrors('paid_on');
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-12', 'note' => 'Seen in the vendor portal'])->assertSessionHasNoErrors();
        $this->assertSame(['2026-06-12'], $this->dates($c, 'paid'));
        $page = $this->calendar();
        $this->assertSame([], $page['attention']);
        $this->assertSame($this->owner->name, $page['answered'][0]['resolvedBy']);
        // Confirming books nothing.
        $this->assertSame(0, JournalEntry::query()->count());

        // The first answer stands; undoing makes it open again.
        $this->put(route('finance.payments.skip', $p))->assertSessionHasErrors('payment');
        $this->put(route('finance.payments.reopen', $p))->assertSessionHasNoErrors();
        $this->put(route('finance.payments.skip', $p))->assertSessionHasNoErrors();
        $this->assertSame(['2026-06-12'], $this->dates($c, 'skipped'));
        $this->assertSame(['payment_confirmed', 'payment_reopened', 'payment_skipped'], ActivityRecord::query()
            ->where('subject_type', Commitment::class)->where('event', 'like', 'payment_%')->orderBy('id')->pluck('event')->all());

        // An answered date survives a change of the commitment.
        $this->put(route('finance.commitments.update', $c), $this->payload(['amount' => '5', 'next_date' => '2026-07-12']))->assertSessionHasNoErrors();
        $this->assertSame('100', (string) (int) $p->fresh()->amount);
    }

    public function test_an_old_payment_just_answered_can_still_be_undone(): void
    {
        $p = $this->first($this->commitment());
        $this->travelTo(CarbonImmutable::parse('2026-08-20 09:00'));
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-12'])->assertSessionHasNoErrors();
        $this->assertSame([$p->id], array_column($this->calendar()['answered'], 'id'));

        $this->travelTo(CarbonImmutable::parse('2026-09-25 09:00'));
        $this->assertSame([], $this->calendar()['answered']);
    }

    public function test_finance_and_whoever_looks_after_it_can_answer(): void
    {
        $role = Role::create(['name' => 'viewer', 'label' => 'viewer']);
        $role->syncPermissions(['finance.view']);
        $viewer = User::factory()->withRole($role, $this->hold)->create();
        $engineer = User::factory()->create();
        $c = $this->commitment(['responsible_ids' => [$engineer->id]]);
        $this->commitment(['description' => 'Rent']);
        $p = $this->first($c);

        $this->actingAs($viewer)->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-10'])->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('finance.payments.index'))->assertForbidden();

        // No finance access: only what they look after, and no balances.
        $this->actingAs($engineer);
        $page = $this->calendar();
        $this->assertSame(['Hosting'], collect($page['upcoming'])->pluck('name')->unique()->all());
        $this->assertSame([], $page['accounts']);
        $this->assertFalse($page['canOpenCommitments']);
        $this->assertTrue($page['auth']['can']['payments']);
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-10'])->assertSessionHasNoErrors();
        $this->put(route('finance.payments.paid', ExpectedPayment::query()->whereRelation('commitment', 'description', 'Rent')->firstOrFail()), ['paid_on' => '2026-06-10'])->assertForbidden();
    }

    public function test_a_posted_draft_is_not_needed_a_second_time(): void
    {
        $c = $this->commitment(['creates_drafts' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-06-12 09:00'));
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame('100', $this->calendar()['accounts'][0]['needed']);

        $entry = app(Ledger::class)->post(JournalEntry::query()->findOrFail($c->fresh()->last_entry_id), $this->owner);
        $page = $this->calendar();
        $this->assertSame([], $page['accounts']);
        // Still waiting for its answer.
        $this->assertSame(['2026-06-12', 'due'], [$page['upcoming'][0]['dueOn'], $page['upcoming'][0]['state']]);

        // Reversed: the money is back and has to leave again.
        app(Ledger::class)->reverse($entry, null, $this->owner);
        $this->assertSame('100', $this->calendar()['accounts'][0]['needed']);
    }

    public function test_the_week_is_checked_against_the_balance(): void
    {
        $this->rate('USD', '0.5', '2026-06-09');
        app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $this->hold->id, 'date' => '2026-06-01', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->hold, '4200')->id,
            'amount' => '120', 'description' => 'Client', 'counterparty_id' => null,
        ], $this->owner, true);
        $this->commitment();                                                                     // 100 EUR on the 12th
        $this->commitment(['description' => 'Figma', 'amount' => '80', 'currency_code' => 'USD', 'next_date' => '2026-06-15']); // 40 EUR
        $this->commitment(['description' => 'Later', 'amount' => '999', 'next_date' => '2026-06-25']);
        $this->commitment(['description' => 'Retainer', 'type' => 'income', 'amount' => '500', 'next_date' => '2026-06-11']);

        $page = $this->calendar();
        $this->assertSame(['140', '120', '20'], [$page['accounts'][0]['needed'], $page['accounts'][0]['balance'], $page['accounts'][0]['short']]);
        $this->assertNull($page['accounts'][0]['dataUntil']);
        // 30 days: 100 + 40 + 999, and the retainer once (11 June; 11 July is beyond the 10th).
        $this->assertSame(['1139', '500'], [$page['totals']['expense'], $page['totals']['income']]);
    }
}
