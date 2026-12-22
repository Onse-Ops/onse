<?php

namespace Tests\Feature\Finance;

use App\Commitments\PaymentAlerts;
use App\Commitments\PaymentCalendar;
use App\Enums\JournalType;
use App\Ledger\Operations\RecordCashflow;
use App\Models\Commitment;
use App\Models\Entity;
use App\Models\ExpectedPayment;
use App\Models\Invoice;
use App\Models\MoneyAccount;
use App\Models\PaymentCard;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Notifications\CardExpiring;
use App\Notifications\CommitmentRenews;
use App\Notifications\PaymentsDigest;
use App\Notifications\ServiceMayBeBlocked;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/** Who hears what about payments, when, and only once. */
class PaymentAlertsTest extends LedgerTestCase
{
    private Entity $hold;

    private MoneyAccount $bank;

    private User $finance;

    private User $engineer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo(CarbonImmutable::parse('2026-06-10 08:15'));
        $this->hold = $this->entity();
        $this->bank = $this->moneyAccount($this->hold);
        $role = Role::create(['name' => 'fin', 'label' => 'fin']);
        $role->syncPermissions(['finance.view', 'finance.post']);
        $this->finance = User::factory()->withRole($role, $this->hold)->create();
        $this->engineer = User::factory()->create();
        $this->actingAs($this->finance);
    }

    /** @param  array<string, mixed>  $over */
    private function commitment(array $over = []): Commitment
    {
        $income = ($over['type'] ?? 'expense') === 'income';
        $this->post(route('finance.commitments.store'), [
            'entity_id' => $this->hold->id, 'type' => 'expense', 'description' => 'Hosting', 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->hold, $income ? '4200' : '6400')->id, 'amount' => '100', 'every_months' => 1, 'next_date' => '2026-06-12',
            'payment_method' => 'card', 'responsible_ids' => [$this->engineer->id], ...$over,
        ])->assertSessionHasNoErrors();

        return Commitment::query()->latest('id')->firstOrFail();
    }

    private function alertOn(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("$day 08:15"));
        $this->artisan('payments:alerts')->assertSuccessful();
    }

    /** @return iterable<string, array{string, int, string}> method, grace days, first urgent day (due 12 June) */
    public static function urgentDays(): iterable
    {
        yield 'three days: the last of them' => ['card', 3, '2026-06-14'];
        yield 'an automatic charge has its own day to arrive' => ['card', 1, '2026-06-13'];
        yield 'by hand it must go out on the day' => ['transfer', 1, '2026-06-12'];
        yield 'no days at all' => ['crypto', 0, '2026-06-12'];
    }

    #[DataProvider('urgentDays')]
    public function test_the_urgent_warning_comes_while_it_can_still_be_paid(string $method, int $grace, string $day): void
    {
        $this->commitment(['payment_method' => $method, 'grace_days' => $grace]);
        $this->alertOn(CarbonImmutable::parse($day)->subDay()->toDateString());
        Notification::assertNotSentTo($this->engineer, ServiceMayBeBlocked::class);

        $this->alertOn($day);
        // Whoever looks after it, and the company's finance; once.
        Notification::assertSentToTimes($this->engineer, ServiceMayBeBlocked::class, 1);
        Notification::assertSentToTimes($this->finance, ServiceMayBeBlocked::class, 1);
        $this->alertOn(CarbonImmutable::parse($day)->addDay()->toDateString());
        Notification::assertSentToTimes($this->engineer, ServiceMayBeBlocked::class, 1);
    }

    public function test_paid_skipped_and_incoming_ones_are_not_urgent(): void
    {
        $paid = $this->commitment();
        $this->commitment(['type' => 'income', 'description' => 'Retainer']);
        $this->travelTo(CarbonImmutable::parse('2026-06-12 10:00'));
        $this->put(route('finance.payments.paid', ExpectedPayment::query()->where('commitment_id', $paid->id)->orderBy('due_on')->firstOrFail()), ['paid_on' => '2026-06-12'])->assertSessionHasNoErrors();

        $this->alertOn('2026-06-20');
        Notification::assertNotSentTo([$this->engineer, $this->finance], ServiceMayBeBlocked::class);
    }

    public function test_the_digest_says_what_is_each_persons_to_do_once_a_day(): void
    {
        $this->commitment(['payment_method' => 'transfer', 'description' => 'Rent', 'next_date' => '2026-06-13']);
        $this->commitment(['next_date' => '2026-06-13']);
        $this->alertOn('2026-06-10');
        // A transfer is said three days ahead, a card charge the day before; finance leaves both to the engineer.
        Notification::assertSentTo($this->engineer, PaymentsDigest::class, fn (PaymentsDigest $n) => array_column($n->soon, 'name') === ['Rent'] && $n->late === [] && $n->short === []);
        Notification::assertSentTo($this->finance, PaymentsDigest::class, fn (PaymentsDigest $n) => $n->soon === [] && $n->short[0]['short'] === '200');
        $this->artisan('payments:alerts')->assertSuccessful();
        Notification::assertSentToTimes($this->engineer, PaymentsDigest::class, 1);

        // Not confirmed yet: the engineer's. May be blocked: finance's too.
        $this->alertOn('2026-06-14');
        Notification::assertSentTo($this->engineer, PaymentsDigest::class, fn (PaymentsDigest $n) => array_column($n->late, 'state') === ['unconfirmed', 'unconfirmed']);
        Notification::assertNotSentTo($this->finance, PaymentsDigest::class, fn (PaymentsDigest $n) => $n->late !== []);
        $this->alertOn('2026-06-16');
        Notification::assertSentTo($this->finance, PaymentsDigest::class, fn (PaymentsDigest $n) => array_column($n->late, 'state') === ['at_risk', 'at_risk']);
    }

    public function test_nothing_to_say_no_email_and_finance_steps_in_when_nobody_is_left(): void
    {
        $this->commitment(['next_date' => '2026-06-30']);
        $this->bankHas('1000');
        $this->alertOn('2026-06-10');
        Notification::assertNothingSent();

        $this->engineer->forceFill(['is_active' => false])->save();
        $this->alertOn('2026-06-29');
        Notification::assertSentTo($this->finance, PaymentsDigest::class, fn (PaymentsDigest $n) => array_column($n->soon, 'name') === ['Hosting']);
        Notification::assertNothingSentTo($this->engineer);
    }

    public function test_an_expiring_card_names_what_to_move(): void
    {
        $holder = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $holder->id]);
        $card = PaymentCard::query()->create(['entity_id' => $this->hold->id, 'label' => 'Visa', 'last4' => '4242', 'expires_on' => '2026-06-30', 'person_id' => $person->id]);
        PaymentCard::query()->create(['entity_id' => $this->hold->id, 'label' => 'Unused', 'last4' => '1111', 'expires_on' => '2026-06-30']);
        $this->commitment(['payment_card_id' => $card->id, 'next_date' => '2026-07-20']);
        $this->commitment(['payment_card_id' => $card->id, 'next_date' => '2026-07-20', 'description' => 'Figma', 'responsible_ids' => [$this->finance->id]]);

        $this->alertOn('2026-06-10');
        Notification::assertSentTo([$holder, $this->finance], CardExpiring::class, fn (CardExpiring $n) => $n->commitments === ['Figma', 'Hosting']);
        Notification::assertSentTo($this->engineer, CardExpiring::class, fn (CardExpiring $n) => $n->commitments === ['Hosting']);
        $this->alertOn('2026-06-11');
        Notification::assertSentToTimes($holder, CardExpiring::class, 1);
        // The new card is watched too.
        $card->refresh()->update(['expires_on' => '2028-06-30']);
        $this->assertNull($card->fresh()->expiry_reminded_at);
    }

    public function test_a_renewal_is_reminded_before_it_is_too_late(): void
    {
        $c = $this->commitment(['next_date' => '2026-12-01', 'every_months' => 12, 'renews_on' => '2026-12-01', 'notice_days' => 30, 'auto_renew' => true]);
        $this->alertOn('2026-10-17');
        Notification::assertNotSentTo($this->engineer, CommitmentRenews::class);
        $this->alertOn('2026-10-18');
        $this->alertOn('2026-10-19');
        Notification::assertSentToTimes($this->engineer, CommitmentRenews::class, 1);
        // The engineer can't set the next date, so finance hears it too.
        Notification::assertSentToTimes($this->finance, CommitmentRenews::class, 1);
        $c->refresh()->update(['renews_on' => '2027-12-01']);
        $this->assertNull($c->fresh()->renewal_reminded_at);
    }

    public function test_the_inbox_counts_and_lists_what_waits(): void
    {
        $this->commitment();
        $p = ExpectedPayment::query()->orderBy('due_on')->firstOrFail();
        $this->travelTo(CarbonImmutable::parse('2026-06-13 09:00'));
        foreach ([$this->finance, $this->engineer] as $user) {
            $page = $this->actingAs($user)->get(route('finance.payments.waiting'))->assertOk();
            $this->assertSame([[$p->id], 1], [array_column($page->inertiaProps('payments'), 'id'), $page->inertiaProps('inboxCount')]);
        }
        $this->assertSame($p->id, $this->get(route('finance.payments.index', ['payment' => $p->id]))->inertiaProps('open'));
        $this->put(route('finance.payments.paid', $p), ['paid_on' => '2026-06-12'])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->get(route('finance.payments.waiting'))->inertiaProps('inboxCount'));
        $this->actingAs(User::factory()->create())->get(route('finance.payments.waiting'))->assertForbidden();
    }

    public function test_every_email_renders_in_every_language(): void
    {
        $card = PaymentCard::query()->create(['entity_id' => $this->hold->id, 'label' => 'Visa', 'last4' => '4242', 'expires_on' => '2026-06-30']);
        $c = $this->commitment(['payment_card_id' => $card->id, 'renews_on' => '2026-07-01', 'notice_days' => 5, 'auto_renew' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-06-16 08:15'));
        $digest = app(PaymentAlerts::class)->digest($this->engineer, CarbonImmutable::today());
        $this->assertNotNull($digest);
        foreach (['en', 'uk', 'ru', 'pt'] as $locale) {
            app()->setLocale($locale);
            foreach ([new ServiceMayBeBlocked(ExpectedPayment::query()->orderBy('due_on')->firstOrFail()), new CardExpiring($card, ['Hosting']), new CommitmentRenews($c), new PaymentsDigest(...$digest)] as $n) {
                $html = (string) $n->toMail($this->engineer)->render();
                $this->assertStringContainsString('Hosting', $html);
                $this->assertStringNotContainsString('**', $html);
                $this->assertStringNotContainsString('Whoops', $html);
                $this->assertDoesNotMatchRegularExpression('/[ (>]:(name|date|amount|currency|company|card|count|late|soon|account)\b/', $html);
            }
        }
    }

    public function test_a_warning_no_mail_server_took_is_sent_the_next_day(): void
    {
        $card = PaymentCard::query()->create(['entity_id' => $this->hold->id, 'label' => 'Visa', 'last4' => '4242', 'expires_on' => '2026-06-30']);
        $c = $this->commitment(['payment_card_id' => $card->id, 'renews_on' => '2026-06-25', 'notice_days' => 1]);
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('down');
            }

            public function __toString(): string
            {
                return 'broken';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
        Notification::swap(new ChannelManager(app()));
        $this->alertOn('2026-06-14');
        $this->assertNull(ExpectedPayment::query()->orderBy('due_on')->firstOrFail()->urgent_notified_at);
        $this->assertNull($card->fresh()->expiry_reminded_at);
        $this->assertNull($c->fresh()->renewal_reminded_at);

        Notification::fake();
        $this->alertOn('2026-06-15');
        Notification::assertSentToTimes($this->engineer, ServiceMayBeBlocked::class, 1);
        Notification::assertSentToTimes($this->engineer, CardExpiring::class, 1);
        Notification::assertSentToTimes($this->engineer, CommitmentRenews::class, 1);
    }

    public function test_emails_link_only_to_pages_their_reader_can_open(): void
    {
        $card = PaymentCard::query()->create(['entity_id' => $this->hold->id, 'label' => 'Visa', 'last4' => '4242', 'expires_on' => '2026-06-30']);
        // Too far ahead to be on the calendar yet.
        $c = $this->commitment(['next_date' => '2026-12-01', 'every_months' => 12, 'renews_on' => '2026-12-01', 'notice_days' => 90]);
        $this->actingAs($this->engineer)->get(route('finance.payments.index'))->assertForbidden();
        $this->assertNull((new CommitmentRenews($c))->toMail($this->engineer)->actionUrl);
        $this->assertNull((new CardExpiring($card, ['Hosting']))->toMail($this->engineer)->actionUrl);
        $this->assertSame(route('finance.commitments.edit', $c), (new CommitmentRenews($c))->toMail($this->finance)->actionUrl);
        $this->actingAs($this->finance)->get(route('finance.commitments.edit', $c))->assertOk();
    }

    public function test_the_urgent_warning_says_what_the_bill_asks(): void
    {
        $this->commitment();
        $p = ExpectedPayment::query()->orderBy('due_on')->firstOrFail();
        $p->setRelation('invoice', (new Invoice)->forceFill(['status' => 'issued', 'type' => 'invoice', 'total' => '130', 'paid_total' => '0', 'currency_code' => 'USD']));
        $this->assertStringContainsString('130 USD', implode(' ', (new ServiceMayBeBlocked($p))->toMail($this->finance)->introLines));
        // Someone without finance access doesn't see the bill.
        $this->assertStringContainsString('100 EUR', implode(' ', (new ServiceMayBeBlocked($p))->toMail($this->engineer)->introLines));
    }

    public function test_the_badge_counts_only_what_the_list_shows(): void
    {
        $this->commitment();
        $role = Role::create(['name' => 'poster', 'label' => 'poster']);
        $role->syncPermissions(['finance.post']);
        $this->travelTo(CarbonImmutable::parse('2026-06-13 09:00'));
        $this->assertSame(0, PaymentCalendar::waitingCount(User::factory()->withRole($role, $this->hold)->create()));
        $this->assertSame(1, PaymentCalendar::waitingCount($this->finance));
    }

    public function test_a_name_never_becomes_a_link_in_an_email(): void
    {
        $this->commitment(['description' => '[Pay here](https://evil.example)', 'payment_method' => 'transfer']);
        $digest = app(PaymentAlerts::class)->digest($this->engineer, CarbonImmutable::today());
        $this->assertNotNull($digest);
        foreach ([new PaymentsDigest(...$digest), new ServiceMayBeBlocked(ExpectedPayment::query()->orderBy('due_on')->firstOrFail())] as $n) {
            $html = (string) $n->toMail($this->engineer)->render();
            $this->assertStringContainsString('[Pay here](https://evil.example)', $html);
            $this->assertStringNotContainsString('href="https://evil.example', $html);
            $this->assertStringContainsString('href="'.route('finance.payments.index'), $html);
        }
    }

    private function bankHas(string $amount): void
    {
        app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $this->hold->id, 'date' => '2026-06-01', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->hold, '4200')->id, 'amount' => $amount, 'description' => 'x',
        ], $this->finance, true);
    }
}
