<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Enums\JournalType;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\Engagement;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Wallet inbox "link" and reopen rules (data-intake QA). */
class WalletIntakeRegressionTest extends CryptoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->rate('USDT', '0.9', '2026-01-15');
    }

    /** @return array{0: WalletTransaction, 1: WalletTransaction} two outgoing USDT transfers (100, 250) */
    private function twoPayments(): array
    {
        $wallet = $this->wallet($this->entity());
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xa', self::WALLET, self::VENDOR, '100'),
            $this->transfer('0xb', self::WALLET, self::VENDOR, '250', log: 1),
        );
        app(SyncWallet::class)->handle($wallet);
        $this->actingAs($this->owner());

        return [WalletTransaction::query()->where('tx_hash', '0xa')->sole(), WalletTransaction::query()->where('tx_hash', '0xb')->sole()];
    }

    private function expense(WalletTransaction $tx): JournalEntry
    {
        $entity = $tx->wallet->entity;
        $this->post(route('finance.wallets.inbox.categorise', $tx), ['action' => 'expense', 'category_id' => $this->account($entity, '6400')->id, 'post' => true])->assertSessionHasNoErrors();

        return $tx->fresh()->journalEntry;
    }

    public function test_link_needs_the_same_amount_and_direction(): void
    {
        [$a, $b] = $this->twoPayments();
        $entry = $this->expense($a);

        // 250 out against an entry that paid 100 out.
        $this->post(route('finance.wallets.inbox.categorise', $b), ['action' => 'link', 'journal_entry_id' => $entry->id])->assertSessionHasErrors('journal_entry_id');
        $this->assertSame(WalletTransaction::PENDING, $b->fresh()->status);
    }

    public function test_link_refuses_an_entry_already_linked_or_reversed(): void
    {
        [$a, $b] = $this->twoPayments();
        $entry = $this->expense($a);
        $b->update(['amount' => '100']);

        // Same amount, but $a already holds that entry.
        $this->post(route('finance.wallets.inbox.categorise', $b), ['action' => 'link', 'journal_entry_id' => $entry->id])->assertSessionHasErrors('journal_entry_id');

        app(Ledger::class)->reverse($entry, CarbonImmutable::parse('2026-01-16'), $this->owner(), 'wrong');
        $this->post(route('finance.wallets.inbox.reopen', $a))->assertSessionHasNoErrors();
        $this->post(route('finance.wallets.inbox.categorise', $b), ['action' => 'link', 'journal_entry_id' => $entry->id])->assertSessionHasErrors('journal_entry_id');
    }

    public function test_link_accepts_the_matching_entry(): void
    {
        [$a, $b] = $this->twoPayments();
        $owner = $this->owner();
        $entity = $a->wallet->entity;
        $gl = $a->walletToken->moneyAccount->glAccount;
        // Booked by hand before the wallet was tracked: 250 USDT out.
        $ledger = app(Ledger::class);
        $entry = $ledger->createDraft($entity, CarbonImmutable::parse('2026-01-15'), 'Vendor', JournalType::Expense, [
            new LineInput($this->account($entity, '6400'), true, 'USDT', BigDecimal::of('250'), BigDecimal::of('0.9')),
            new LineInput($gl, false, 'USDT', BigDecimal::of('250'), BigDecimal::of('0.9')),
        ], $owner);
        $ledger->post($entry, $owner);

        $this->post(route('finance.wallets.inbox.categorise', $b), ['action' => 'link', 'journal_entry_id' => $entry->id])->assertSessionHasNoErrors();
        $this->assertSame($entry->id, $b->fresh()->journal_entry_id);
        // Linked, not created by the inbox: reopening leaves the entry alone.
        $this->post(route('finance.wallets.inbox.reopen', $b))->assertSessionHasNoErrors();
        $this->assertTrue($entry->fresh()->isPosted());
    }

    public function test_inbox_cannot_link_payroll_entries_but_legacy_links_can_be_reopened(): void
    {
        [$a] = $this->twoPayments();
        $owner = $this->owner();
        $entity = $a->wallet->entity;
        $ledger = app(Ledger::class);
        $pay = $ledger->createDraft($entity, CarbonImmutable::parse('2026-01-15'), 'Payroll 2026-01', JournalType::PayrollPayment, [
            new LineInput($this->account($entity, '2200'), true, 'USDT', BigDecimal::of('100'), BigDecimal::of('0.9')),
            new LineInput($a->walletToken->moneyAccount->glAccount, false, 'USDT', BigDecimal::of('100'), BigDecimal::of('0.9')),
        ], $owner, ['source' => 'payroll']);
        $ledger->post($pay, $owner);

        $this->post(route('finance.wallets.inbox.categorise', $a), ['action' => 'link', 'journal_entry_id' => $pay->id])->assertSessionHasErrors('journal_entry_id');

        // Linked that way before the fix: no payroll payment holds it, so it can go back.
        $a->update(['status' => WalletTransaction::CATEGORISED, 'journal_entry_id' => $pay->id]);
        $this->post(route('finance.wallets.inbox.reopen', $a))->assertSessionHasNoErrors();
        $this->assertSame(WalletTransaction::PENDING, $a->fresh()->status);
        $this->assertTrue($pay->fresh()->isPosted());
    }

    public function test_payroll_payout_link_stays_with_the_run(): void
    {
        [$a] = $this->twoPayments();
        $entity = $a->wallet->entity;
        $person = Person::factory()->create();
        // The transfer goes to their approved address.
        $person->forceFill(['payout_details' => ['crypto_address' => $a->to_address, 'crypto_network' => 'ethereum']])->save();
        $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $engagement->compensations()->create(['amount' => '90', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $this->post(route('payroll.store'), ['entity_id' => $entity->id, 'month' => '2026-01'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();

        $this->post(route('payroll.pay', $run), [
            'money_account_id' => $a->walletToken->money_account_id, 'date' => '2026-01-31', 'rate' => '0.9', 'wallet_transaction_id' => $a->id,
            'items' => [['line_id' => $run->lines()->sole()->id, 'paid' => '100', 'settled' => '90']],
        ])->assertSessionHasNoErrors();
        $this->assertSame(WalletTransaction::CATEGORISED, $a->fresh()->status);

        $this->post(route('finance.wallets.inbox.reopen', $a))->assertSessionHasErrors();
        $this->post(route('payroll.payments.reverse', $run->payments()->sole()))->assertSessionHasNoErrors();
        $this->assertSame(WalletTransaction::PENDING, $a->fresh()->status);
    }
}
