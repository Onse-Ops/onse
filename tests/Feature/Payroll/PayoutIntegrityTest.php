<?php

namespace Tests\Feature\Payroll;

use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use App\Notifications\PayoutDetailsChanged;
use App\People\PayoutSeal;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Finance\LedgerTestCase;

/** Payout details: sealed to their person, snapshotted on approval, matched on payment. */
class PayoutIntegrityTest extends LedgerTestCase
{
    private const JANE = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    private const OTHER = 'TXLAQ63Xg1NAzckPwKHvzw7CSEmLMEqcdj';

    private Entity $entity;

    private Person $jane;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entity = $this->entity();
        $this->jane = Person::factory()->create(['legal_name' => 'Jane Doe']);
        $this->jane->forceFill(['payout_details' => ['crypto_address' => self::JANE, 'crypto_network' => 'tron']])->save();
        $this->actingAs($this->owner());
        $this->rate('USDT', '0.9', '2026-11-27');
    }

    private function approvedRun(): PayrollRun
    {
        $e = Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => '1000', 'currency_code' => 'USDT', 'effective_from' => '2026-01-01', 'payout_method' => 'crypto']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->latest('id')->firstOrFail();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();

        return $run;
    }

    /** @return array{MoneyAccount, WalletTransaction} */
    private function transferTo(string $address): array
    {
        $usdt = $this->moneyAccount($this->entity, 'USDT', MoneyAccountType::CryptoWallet, 'Treasury');
        $wallet = Wallet::query()->create(['entity_id' => $this->entity->id, 'chain' => 'tron', 'address' => 'TTreasury00000000000000000000000', 'label' => 'T', 'custodian' => 'self', 'sync_from' => '2026-01-01', 'pays_payroll' => true]);
        $token = WalletToken::query()->create(['wallet_id' => $wallet->id, 'token' => 'USDT', 'currency_code' => 'USDT', 'decimals' => 6, 'money_account_id' => $usdt->id]);
        $tx = WalletTransaction::query()->create(['wallet_id' => $wallet->id, 'wallet_token_id' => $token->id, 'tx_hash' => 'h', 'log_index' => 0, 'occurred_at' => '2026-12-01 10:00:00', 'direction' => 'out', 'from_address' => $wallet->address, 'to_address' => $address, 'amount' => '1000', 'currency_code' => 'USDT']);

        return [$usdt, $tx];
    }

    public function test_the_seal_binds_the_details_to_their_person(): void
    {
        $this->assertTrue($this->jane->fresh()->payoutIntact());
        $this->assertNotSame(PayoutSeal::sign(1, ['iban' => 'X']), PayoutSeal::sign(2, ['iban' => 'X']));
        $this->assertTrue(PayoutSeal::valid(1, null, null));
        $this->assertSame('TR7NHq…Lj6t', PayoutSeal::short(self::JANE));

        // Someone with database access copies Jane's (encrypted) details onto another person.
        $mallory = Person::factory()->create();
        DB::table('persons')->where('id', $mallory->id)->update(['payout_details' => DB::table('persons')->where('id', $this->jane->id)->value('payout_details')]);
        $this->assertFalse($mallory->fresh()->payoutIntact());

        // Or swaps the seal too: still bound to Jane's id.
        DB::table('persons')->where('id', $mallory->id)->update(['payout_seal' => $this->jane->fresh()->payout_seal]);
        $this->assertFalse($mallory->fresh()->payoutIntact());
    }

    public function test_payroll_refuses_details_changed_outside_the_app(): void
    {
        $other = Person::factory()->create();
        $other->forceFill(['payout_details' => ['crypto_address' => self::OTHER, 'crypto_network' => 'tron']])->save();
        DB::table('persons')->where('id', $this->jane->id)->update(['payout_details' => DB::table('persons')->where('id', $other->id)->value('payout_details')]);

        $e = Engagement::query()->create(['person_id' => $this->jane->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $e->compensations()->create(['amount' => '1000', 'currency_code' => 'USDT', 'effective_from' => '2026-01-01', 'payout_method' => 'crypto']);
        $this->post(route('payroll.store'), ['entity_id' => $this->entity->id, 'month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->latest('id')->firstOrFail();

        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p->where('run.lines.0.payoutProblem', fn ($m) => str_contains((string) $m, 'integrity check')));
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasErrors('run');
        $this->assertSame('submitted', $run->fresh()->status->value);
    }

    public function test_a_matched_transfer_must_go_to_the_approved_address(): void
    {
        $run = $this->approvedRun();
        $line = $run->lines()->sole();
        [$usdt, $tx] = $this->transferTo(self::OTHER);
        $pay = ['money_account_id' => $usdt->id, 'date' => '2026-12-01', 'rate' => '0.9', 'wallet_transaction_id' => $tx->id, 'items' => [['line_id' => $line->id, 'paid' => '1000']]];

        $this->post(route('payroll.pay', $run), $pay)->assertSessionHasErrors('other_address');
        $this->assertSame(0, $run->payments()->count());

        // Said on purpose: booked, and on the record.
        $this->post(route('payroll.pay', $run), [...$pay, 'other_address' => true])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('activity_log', ['event' => 'paid_to_other_address', 'subject_id' => $run->id]);
    }

    public function test_the_approved_address_matches_without_confirmation(): void
    {
        $run = $this->approvedRun();
        [$usdt, $tx] = $this->transferTo(self::JANE);

        $this->post(route('payroll.pay', $run), ['money_account_id' => $usdt->id, 'date' => '2026-12-01', 'rate' => '0.9', 'wallet_transaction_id' => $tx->id, 'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '1000']]])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('activity_log', ['event' => 'paid_to_other_address']);
    }

    public function test_a_run_pays_the_details_approved_with_it_until_recalculated(): void
    {
        $run = $this->approvedRun();
        // The company has a TRON wallet (so nothing else is wrong with the line).
        [$usdt, $tx] = $this->transferTo(self::OTHER);
        $this->jane->fresh()->forceFill(['payout_details' => ['crypto_address' => self::OTHER, 'crypto_network' => 'tron']])->save();

        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p
            ->where('run.lines.0.person.cryptoAddress', self::JANE)
            ->where('run.lines.0.payoutProblem', fn ($m) => str_contains((string) $m, 'Recalculate')));

        // A snapshot moved to another line (or edited) fails the check too.
        $line = $run->lines()->sole();
        $snapshot = $line->payout_snapshot;
        $line->payout_snapshot = ['details' => ['crypto_address' => self::OTHER, 'crypto_network' => 'tron'], 'seal' => $snapshot['seal'] ?? null];
        $line->save();
        $this->post(route('payroll.pay', $run), ['money_account_id' => $usdt->id, 'date' => '2026-12-01', 'rate' => '0.9', 'wallet_transaction_id' => $tx->id, 'other_address' => true, 'items' => [['line_id' => $line->id, 'paid' => '1000']]])
            ->assertSessionHasErrors('wallet_transaction_id');
        $line->payout_snapshot = $snapshot;
        $line->save();

        $this->post(route('payroll.recalculate', $run))->assertSessionHasNoErrors();
        $this->get(route('payroll.show', $run))->assertInertia(fn ($p) => $p
            ->where('run.lines.0.person.cryptoAddress', self::OTHER)
            ->where('run.lines.0.payoutProblem', null));
    }

    public function test_the_person_is_told_of_every_change_and_tampered_requests_are_not_approved(): void
    {
        Notification::fake();
        $user = $this->userWithRole(SystemRole::Employee);
        $this->jane->forceFill(['user_id' => $user->id])->save();

        $this->actingAs($user)->put(route('portal.payout'), ['crypto_address' => self::OTHER, 'crypto_network' => 'tron'])->assertSessionHasNoErrors();
        Notification::assertSentOnDemand(PayoutDetailsChanged::class, fn (PayoutDetailsChanged $n, array $channels, AnonymousNotifiable $to) => $n->what === 'requested' && in_array(mb_strtolower($user->email), $to->routes['mail'], true));

        $mail = (new PayoutDetailsChanged('requested', ['crypto_address' => self::OTHER, 'crypto_network' => 'tron']))->toMail(new AnonymousNotifiable);
        $this->assertStringContainsString('TXLAQ6…qcdj', implode("\n", $mail->introLines));
        $this->assertStringNotContainsString(self::OTHER, implode("\n", $mail->introLines));

        // The request is swapped in the database before HR looks at it.
        $jane = $this->jane->fresh();
        DB::table('persons')->where('id', $jane->id)->update(['payout_pending_seal' => str_repeat('0', 64)]);
        $this->actingAs($this->owner())->post(route('persons.payout', $jane), ['approve' => true, 'pending_at' => $jane->payout_pending_at->toIso8601String()])
            ->assertSessionHasErrors('payout');
        $this->assertSame(self::JANE, $jane->fresh()->payout_details['crypto_address']);
        $this->get(route('persons.show', $jane))->assertInertia(fn ($p) => $p->where('payout.pendingIntact', false)->where('payout.currentIntact', true));

        // Submitted again through the app (a new request: nothing cached): approved, and the person is told.
        $this->actingAs($user->fresh())->put(route('portal.payout'), ['crypto_address' => self::OTHER, 'crypto_network' => 'tron'])->assertSessionHasNoErrors();
        $jane = $jane->fresh();
        $this->actingAs($this->owner())->post(route('persons.payout', $jane), ['approve' => true, 'pending_at' => $jane->payout_pending_at->toIso8601String()])
            ->assertSessionHasNoErrors();
        $this->assertTrue($jane->fresh()->payoutIntact());
        $this->assertSame(self::OTHER, $jane->fresh()->payout_details['crypto_address']);
        Notification::assertSentOnDemand(PayoutDetailsChanged::class, fn (PayoutDetailsChanged $n) => $n->what === 'approved');
    }

    public function test_an_owner_approves_their_own_details_only_when_nobody_else_can(): void
    {
        $owner = $this->owner();
        $me = Person::factory()->create(['user_id' => $owner->id]);
        $me->forceFill(['payout_pending' => ['crypto_address' => self::OTHER, 'crypto_network' => 'tron'], 'payout_pending_at' => now()])->sealPayout();
        $me->save();
        $decide = fn () => $this->actingAs($owner)->post(route('persons.payout', $me), ['approve' => true, 'pending_at' => $me->fresh()->payout_pending_at->toIso8601String()]);

        // Another owner (set up above) could approve it: they must.
        $this->actingAs($owner)->get(route('persons.show', $me))->assertInertia(fn ($p) => $p->where('payout.canApprove', false));
        $decide()->assertForbidden();

        // Unless the instance allows owners to approve their own.
        config(['onse.payout_self_approval' => true]);
        $this->actingAs($owner)->get(route('persons.show', $me))->assertInertia(fn ($p) => $p->where('payout.canApprove', true)->where('payout.selfApproval', true));
        config(['onse.payout_self_approval' => false]);

        // The only one who could: allowed, and on the record.
        User::query()->whereKeyNot($owner->id)->update(['is_active' => false]);
        $decide()->assertSessionHasNoErrors();
        $this->assertSame(self::OTHER, $me->fresh()->payout_details['crypto_address']);
        $this->assertDatabaseHas('activity_log', ['event' => 'payout_self_approved', 'subject_id' => $me->id]);
    }
}
