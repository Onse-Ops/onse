<?php

namespace Tests\Feature\Crypto;

use App\Crypto\CategoriseTransaction;
use App\Crypto\ChainClient;
use App\Crypto\ChainClients;
use App\Crypto\SyncWallet;
use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Ledger\EntryChanges;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\Operations\RecordCashflow;
use App\Ledger\Reports\TrialBalance;
use App\Models\JournalEntry;
use App\Models\Wallet;
use App\Models\WalletRule;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

class WalletBookkeepingTest extends CryptoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->rate('USDT', '0.9', '2026-01-15');
        $this->rate('ETH', '3000', '2026-01-15');
    }

    public function test_creating_a_wallet_adds_money_accounts_per_asset(): void
    {
        $wallet = $this->wallet($this->entity());

        $this->assertSame(['USDT', 'native'], $wallet->tokens->pluck('token')->sort()->values()->all());
        $native = $this->token($wallet, 'native');
        $this->assertSame('ETH', $native->currency_code);
        $this->assertSame('ETH', $native->moneyAccount->glAccount->currency_code);
        $this->assertSame('1201', $native->moneyAccount->glAccount->code);

        $this->expectException(LedgerException::class);
        $this->wallet($this->entity('B'), strtoupper(self::WALLET)); // same address, case differs
    }

    public function test_invalid_addresses_are_refused(): void
    {
        $this->expectException(LedgerException::class);
        $this->wallet($this->entity(), '0xnothex');
    }

    public function test_sync_imports_once_and_respects_the_start_date(): void
    {
        $wallet = $this->wallet($this->entity());
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xold', self::VENDOR, self::WALLET, '5', at: '2025-12-31 23:00:00'),
            $this->transfer('0xin', self::VENDOR, self::WALLET, '100'),
            $this->transfer('0xout', self::WALLET, self::VENDOR, '40', log: 3),
        );
        $this->chain->balances[self::WALLET.'|USDT'] = '60';

        $this->assertSame(2, app(SyncWallet::class)->handle($wallet)['imported']);
        $this->assertSame(0, app(SyncWallet::class)->handle($wallet)['imported']);

        $this->assertSame(['in', 'out'], WalletTransaction::query()->orderBy('id')->pluck('direction')->all());
        $this->assertSame('60', (string) BigDecimal::of($this->token($wallet, 'USDT')->onchain_balance)->strippedOfTrailingZeros());
        $this->assertNotNull($wallet->fresh()->last_synced_at);
    }

    public function test_sync_failures_are_recorded(): void
    {
        $wallet = $this->wallet($this->entity());
        $this->chain->transfers = [];
        $failing = new class extends FakeChainClient
        {
            public function transfers(Wallet $wallet, WalletToken $token): array
            {
                throw new \RuntimeException('rate limited');
            }
        };
        $this->app->instance(ChainClients::class, new class($failing) extends ChainClients
        {
            public function __construct(private readonly ChainClient $c) {}

            public function for(Wallet $wallet): ChainClient
            {
                return $this->c;
            }
        });

        $this->assertSame('rate limited', app(SyncWallet::class)->handle($wallet)['error']);
        $this->assertSame('rate limited', $wallet->fresh()->last_sync_error);
    }

    public function test_token_expense_books_its_network_fee_in_the_same_entry(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xpay', self::WALLET, self::VENDOR, '500', log: 2));
        $this->chain->add($wallet, 'native', $this->transfer('0xpay', self::WALLET, '0xdac17f958d2ee523a2206206994597c13d831ec7', '0', fee: '0.001'));
        app(SyncWallet::class)->handle($wallet);

        $payment = WalletTransaction::query()->where('currency_code', 'USDT')->sole();
        $entry = app(CategoriseTransaction::class)->handle($payment, 'expense', ['category_id' => $this->account($hold, '6150')->id], $this->owner(), post: true);

        $this->assertTrue($entry->isPosted());
        $lines = $entry->lines()->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->code => (string) BigDecimal::of($l->debit)->minus($l->credit)->strippedOfTrailingZeros()]);
        $this->assertEquals(['6150' => '450', $this->token($wallet, 'USDT')->moneyAccount->glAccount->code => '-450', '6810' => '3', '1201' => '-3'], $lines->all());
        $this->assertSame(0, WalletTransaction::query()->pending()->count(), 'the fee-only item is resolved too');
        $this->assertTrue(app(TrialBalance::class)->build($hold, CarbonImmutable::parse('2026-01-31'))['balanced']);
    }

    public function test_income_fee_only_ignore_and_link(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '1000'), $this->transfer('0xspam', self::VENDOR, self::WALLET, '0.01'));
        $this->chain->add($wallet, 'native', $this->transfer('0xapprove', self::WALLET, self::VENDOR, '0', fee: '0.0005'));
        app(SyncWallet::class)->handle($wallet);
        $owner = $this->owner();
        $categorise = app(CategoriseTransaction::class);

        $income = $categorise->handle(WalletTransaction::query()->where('tx_hash', '0xinc')->sole(), 'income', ['category_id' => $this->account($hold, '4200')->id], $owner, post: true);
        $this->assertSame('income', $income->type->value);

        $fee = $categorise->handle(WalletTransaction::query()->where('tx_hash', '0xapprove')->sole(), 'fee', [], $owner, post: true);
        $this->assertSame(2, $fee->lines()->count());

        $categorise->handle(WalletTransaction::query()->where('tx_hash', '0xspam')->sole(), 'ignore', [], $owner, post: true);
        $this->assertSame('ignored', WalletTransaction::query()->where('tx_hash', '0xspam')->value('status'));

        // Wrong direction is refused.
        $this->chain->add($wallet, 'USDT', $this->transfer('0xin2', self::VENDOR, self::WALLET, '5', log: 9));
        app(SyncWallet::class)->handle($wallet);
        try {
            $categorise->handle(WalletTransaction::query()->where('tx_hash', '0xin2')->sole(), 'expense', ['category_id' => $this->account($hold, '6400')->id], $owner, post: true);
            $this->fail('Incoming booked as expense');
        } catch (LedgerException) {
            $this->addToAssertionCount(1);
        }

        // Link only to an entry moving the same amount through the wallet.
        try {
            $categorise->handle(WalletTransaction::query()->where('tx_hash', '0xin2')->sole(), 'link', ['journal_entry_id' => $income->id], $owner, post: true);
            $this->fail('Linked a 5 USDT transfer to a 1000 USDT entry');
        } catch (LedgerException $e) {
            $this->assertSame('journal_entry_id', $e->field);
        }
    }

    public function test_token_amounts_paid_as_fees_book_to_network_fees(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xsmall', self::WALLET, self::OTHER, '3.044864', log: 1),
            $this->transfer('0xbig', self::WALLET, self::OTHER, '50', log: 2),
            $this->transfer('0xin', self::OTHER, self::WALLET, '3', log: 3),
        );
        app(SyncWallet::class)->handle($wallet);
        $tx = fn (string $hash) => WalletTransaction::query()->where('tx_hash', $hash)->sole();
        $this->assertTrue($tx('0xsmall')->looksLikeFee());
        $this->assertFalse($tx('0xbig')->looksLikeFee());
        $this->assertFalse($tx('0xin')->looksLikeFee());

        // Bulk "book fees" takes the small one and leaves a real payment alone.
        $this->actingAs($this->owner())->post(route('finance.wallets.inbox.bulk'), ['action' => 'fee', 'ids' => [$tx('0xsmall')->id, $tx('0xbig')->id]])->assertSessionHasNoErrors();
        $entry = $tx('0xsmall')->journalEntry;
        $this->assertTrue($entry->isPosted());
        $lines = $entry->lines()->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->code => (string) BigDecimal::of($l->debit)->minus($l->credit)->strippedOfTrailingZeros()]);
        $this->assertEquals(['6810' => '2.74', $this->token($wallet, 'USDT')->moneyAccount->glAccount->code => '-2.74'], $lines->all());
        $this->assertSame('pending', $tx('0xbig')->status);

        // One by one, any outgoing transfer can be a fee; incoming never.
        $this->post(route('finance.wallets.inbox.categorise', $tx('0xbig')), ['action' => 'fee'])->assertSessionHasNoErrors();
        $this->post(route('finance.wallets.inbox.categorise', $tx('0xin')), ['action' => 'fee'])->assertSessionHasErrors('action');
    }

    public function test_a_fee_rule_books_a_fee_service_automatically(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->actingAs($this->owner())->post(route('finance.wallets.rules.store'), ['entity_id' => $hold->id, 'name' => 'Energy fee', 'direction' => 'out', 'counterparty_address' => self::OTHER,
            'currency_code' => 'USDT', 'action' => 'fee', 'auto_post' => true, 'priority' => 10, 'is_active' => true])->assertSessionHasNoErrors();
        $this->chain->add($wallet, 'USDT', $this->transfer('0xfee', self::WALLET, self::OTHER, '5', log: 1));

        app(SyncWallet::class)->handle($wallet);

        $entry = WalletTransaction::query()->sole()->journalEntry;
        $this->assertTrue($entry->isPosted());
        $this->assertSame(['6810'], $entry->lines()->with('account')->get()->filter(fn ($l) => BigDecimal::of($l->debit)->isPositive())->map(fn ($l) => $l->account->code)->values()->all());
    }

    public function test_reopen_deletes_drafts_and_requires_reversal_of_posted_entries(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '100'));
        app(SyncWallet::class)->handle($wallet);
        $tx = WalletTransaction::query()->sole();
        $owner = $this->owner();
        $categorise = app(CategoriseTransaction::class);

        $draft = $categorise->handle($tx, 'income', ['category_id' => $this->account($hold, '4200')->id], $owner, post: false);
        $categorise->reopen($tx, $owner);
        $this->assertNull($draft->fresh());
        $this->assertSame('pending', $tx->fresh()->status);

        $posted = $categorise->handle($tx, 'income', ['category_id' => $this->account($hold, '4200')->id], $owner, post: true);
        try {
            $categorise->reopen($tx, $owner);
            $this->fail('Reopened a posted entry');
        } catch (LedgerException) {
            $this->addToAssertionCount(1);
        }

        app(Ledger::class)->reverse($posted, null, $owner);
        $categorise->reopen($tx, $owner);
        $this->assertSame('pending', $tx->fresh()->status);
    }

    public function test_reversing_a_booked_transfer_sends_it_back_to_the_inbox(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '100'));
        app(SyncWallet::class)->handle($wallet);
        $tx = WalletTransaction::query()->sole();
        $owner = $this->owner();
        $categorise = app(CategoriseTransaction::class);

        $posted = $categorise->handle($tx, 'income', ['category_id' => $this->account($hold, '4200')->id], $owner, post: true);
        app(EntryChanges::class)->reverse($posted, null, $owner, 'No description');

        $this->assertSame('pending', $tx->fresh()->status);
        $this->assertNull($tx->fresh()->journal_entry_id);

        // Booked again, now with its description.
        $again = $categorise->handle($tx->fresh(), 'income', ['category_id' => $this->account($hold, '4200')->id, 'description' => 'Client payment'], $owner, post: true);
        $this->assertSame('Client payment', $again->description);
        $this->assertSame($again->id, $tx->fresh()->journal_entry_id);
    }

    public function test_rules_do_not_rebook_a_transfer_a_person_sent_back(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'Income', 'direction' => 'in', 'action' => 'income', 'category_id' => $this->account($hold, '4200')->id, 'auto_post' => true, 'priority' => 10]);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '100'));
        app(SyncWallet::class)->handle($wallet);
        $tx = WalletTransaction::query()->sole();
        $booked = $tx->journalEntry;
        $this->assertTrue($booked->isPosted());

        app(EntryChanges::class)->reverse($booked, null, $this->owner(), 'Wrong category');
        app(SyncWallet::class)->handle($wallet);

        $this->assertSame('pending', $tx->fresh()->status);
        $this->assertTrue($tx->fresh()->manual_only);
        $this->assertSame(2, JournalEntry::query()->count(), 'the entry and its reversal, no new booking');
    }

    public function test_own_wallet_matching_skips_transfers_a_person_sent_back(): void
    {
        $hold = $this->entity();
        $a = $this->wallet($hold, self::WALLET, label: 'A');
        $b = $this->wallet($hold, self::OTHER, label: 'B');
        $this->chain->add($a, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '300', log: 1));
        $this->chain->add($b, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '300', log: 1));
        app(SyncWallet::class)->handle($a);
        app(SyncWallet::class)->handle($b);
        $entry = JournalEntry::query()->sole();

        app(EntryChanges::class)->reverse($entry, null, $this->owner(), 'Rebook with a description');
        app(SyncWallet::class)->handle($a);
        app(SyncWallet::class)->handle($b);

        $this->assertSame(2, WalletTransaction::query()->pending()->count());
        $this->assertSame(2, JournalEntry::query()->count());
    }

    public function test_reversing_a_linked_entry_frees_the_transfer_for_a_new_one(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '100'));
        app(SyncWallet::class)->handle($wallet);
        $tx = WalletTransaction::query()->sole();
        $owner = $this->owner();
        $categorise = app(CategoriseTransaction::class);
        $money = $this->token($wallet, 'USDT')->moneyAccount;

        $first = app(RecordCashflow::class)->handle(JournalType::Income, ['entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $money->id, 'category_id' => $this->account($hold, '4200')->id, 'amount' => '100', 'description' => ''], $owner, post: true);
        $categorise->handle($tx, 'link', ['journal_entry_id' => $first->id], $owner, post: true);

        app(EntryChanges::class)->reverse($first, null, $owner, 'No description');
        $this->assertSame('pending', $tx->fresh()->status);

        $second = app(RecordCashflow::class)->handle(JournalType::Income, ['entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $money->id, 'category_id' => $this->account($hold, '4200')->id, 'amount' => '100', 'description' => 'Client payment'], $owner, post: true);
        $this->assertSame([$second->id], $categorise->linkCandidates($tx->fresh())->pluck('id')->all());
        $categorise->handle($tx->fresh(), 'link', ['journal_entry_id' => $second->id], $owner, post: true);
        $this->assertSame($second->id, $tx->fresh()->journal_entry_id);
    }

    public function test_reversing_an_intercompany_booking_reverses_its_fee_and_frees_both_sides(): void
    {
        $hold = $this->entity('HOLD');
        $ops = $this->entity('OPS');
        $wallet = $this->wallet($hold);
        $target = $this->moneyAccount($ops, 'USDT', MoneyAccountType::CryptoWallet, 'Ops wallet');
        $this->chain->add($wallet, 'USDT', $this->transfer('0xic', self::WALLET, self::OTHER, '1000', log: 4));
        $this->chain->add($wallet, 'native', $this->transfer('0xic', self::WALLET, self::OTHER, '0', fee: '0.002'));
        app(SyncWallet::class)->handle($wallet);
        $owner = $this->owner();

        $a = app(CategoriseTransaction::class)->handle(WalletTransaction::query()->where('currency_code', 'USDT')->sole(), 'intercompany', ['money_account_id' => $target->id], $owner, post: true);
        app(EntryChanges::class)->reverse($a, null, $owner, 'Wrong company');

        $this->assertTrue(JournalEntry::query()->findOrFail($a->meta['fee_entry_id'])->reversedBy()->exists());
        $this->assertSame(0, WalletTransaction::query()->where('status', '!=', 'pending')->count());
        // Network fees net to zero once the fee entry is reversed.
        $this->assertSame(0, JournalEntry::query()->where('entity_id', $hold->id)->whereDoesntHave('reversedBy')->whereNull('reversal_of_id')->count());
    }

    public function test_transfers_between_own_wallets_are_matched_automatically(): void
    {
        $hold = $this->entity();
        $a = $this->wallet($hold, self::WALLET, label: 'A');
        $b = $this->wallet($hold, self::OTHER, label: 'B');
        $this->chain->add($a, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '300', log: 1));
        $this->chain->add($b, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '300', log: 1));

        app(SyncWallet::class)->handle($a);
        $this->assertSame(1, WalletTransaction::query()->pending()->count(), 'waits for the other side');
        app(SyncWallet::class)->handle($b);

        $this->assertSame(0, WalletTransaction::query()->pending()->count());
        $entry = JournalEntry::query()->sole();
        $this->assertSame('transfer', $entry->type->value);
        $this->assertTrue($entry->isPosted());
        $this->assertSame(2, WalletTransaction::query()->where('journal_entry_id', $entry->id)->count());
    }

    public function test_rules_categorise_and_optionally_post(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'Hosting', 'direction' => 'out', 'counterparty_address' => strtoupper(self::VENDOR), 'action' => 'expense', 'category_id' => $this->account($hold, '6400')->id, 'auto_post' => true, 'priority' => 10]);
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'Dust', 'direction' => 'in', 'currency_code' => 'USDT', 'action' => 'ignore', 'priority' => 20]);
        $this->chain->add($wallet, 'USDT',
            $this->transfer('0xhost', self::WALLET, self::VENDOR, '20', log: 1),
            $this->transfer('0xdust', self::OTHER, self::WALLET, '0.001', log: 2),
            $this->transfer('0xother', self::WALLET, self::OTHER, '1', log: 3),
        );

        app(SyncWallet::class)->handle($wallet);

        $this->assertTrue(WalletTransaction::query()->where('tx_hash', '0xhost')->sole()->journalEntry->isPosted());
        $this->assertSame('ignored', WalletTransaction::query()->where('tx_hash', '0xdust')->value('status'));
        $this->assertSame('pending', WalletTransaction::query()->where('tx_hash', '0xother')->value('status'));
    }

    public function test_missing_rates_leave_items_in_the_inbox(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'All out', 'direction' => 'out', 'action' => 'expense', 'category_id' => $this->account($hold, '6400')->id, 'auto_post' => true]);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xlate', self::WALLET, self::VENDOR, '20', at: '2026-03-01 10:00:00'));

        app(SyncWallet::class)->handle($wallet);

        $this->assertSame('pending', WalletTransaction::query()->value('status'));
    }

    public function test_intercompany_from_a_wallet_books_the_fee_separately(): void
    {
        $hold = $this->entity('HOLD');
        $ops = $this->entity('OPS');
        $wallet = $this->wallet($hold);
        $target = $this->moneyAccount($ops, 'USDT', MoneyAccountType::CryptoWallet, 'Ops wallet');
        $this->chain->add($wallet, 'USDT', $this->transfer('0xic', self::WALLET, self::OTHER, '1000', log: 4));
        $this->chain->add($wallet, 'native', $this->transfer('0xic', self::WALLET, self::OTHER, '0', fee: '0.002'));
        app(SyncWallet::class)->handle($wallet);
        $owner = $this->owner();

        $a = app(CategoriseTransaction::class)->handle(WalletTransaction::query()->where('currency_code', 'USDT')->sole(), 'intercompany', ['money_account_id' => $target->id], $owner, post: true);

        $this->assertSame('intercompany', $a->type->value);
        $this->assertNotNull($a->meta['fee_entry_id']);
        $this->assertTrue(JournalEntry::query()->find($a->meta['fee_entry_id'])->isPosted());
        $this->assertSame(4, JournalEntry::query()->count() + 1); // pair + fee entry = 3
        $this->assertSame(0, WalletTransaction::query()->pending()->count());
        $this->assertSame('wallet', $a->sibling()->meta['source']);
    }

    public function test_http_endpoints_and_permissions(): void
    {
        $hold = $this->entity();
        $finance = $this->userWithRole(SystemRole::Finance);

        $this->actingAs($finance)->post(route('finance.wallets.store'), [
            'entity_id' => $hold->id, 'chain' => 'ethereum', 'address' => self::WALLET, 'label' => 'Treasury',
            'custodian' => 'self', 'sync_from' => '2026-01-01', 'tokens' => ['USDT', 'USDC'],
        ])->assertSessionHasNoErrors();
        $wallet = Wallet::query()->sole();
        $this->assertSame(3, $wallet->tokens()->count());

        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '100'));
        $this->chain->balances[self::WALLET.'|USDT'] = '150';
        $this->actingAs($finance)->post(route('finance.wallets.sync', $wallet))->assertSessionHasNoErrors();
        $tx = WalletTransaction::query()->sole();

        $this->actingAs($finance)->get(route('finance.wallets.inbox'))->assertInertia(fn ($p) => $p->component('finance/wallets/inbox')->has('items.data', 1));
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->post(route('finance.wallets.inbox.categorise', $tx), ['action' => 'ignore'])->assertForbidden();

        $this->actingAs($finance)->post(route('finance.wallets.inbox.categorise', $tx), ['action' => 'income', 'category_id' => $this->account($hold, '4200')->id])->assertSessionHasNoErrors();
        $this->assertSame('categorised', $tx->fresh()->status);

        // 150 on-chain vs 100 booked → book the 50 held before tracking started.
        $this->actingAs($finance)->get(route('finance.wallets.index'))->assertInertia(fn ($p) => $p->where('wallets.0.tokens', fn ($tokens) => collect($tokens)->firstWhere('currency', 'USDT')['difference'] === '50'));
        $usdt = $wallet->tokens()->where('token', 'USDT')->first();
        $this->rate('USDT', '0.9', '2025-12-31');
        $this->actingAs($finance)->post(route('finance.wallets.opening', [$wallet, $usdt]))->assertSessionHasNoErrors();
        $opening = JournalEntry::query()->where('type', 'opening_balance')->sole();
        $this->assertSame('2025-12-31', $opening->date->toDateString());

        $this->actingAs($finance)->get(route('finance.wallets.index'))->assertInertia(fn ($p) => $p->where('wallets.0.tokens', fn ($tokens) => collect($tokens)->firstWhere('currency', 'USDT')['reconciled'] === true));

        // Rules page and validation.
        $this->actingAs($finance)->post(route('finance.wallets.rules.store'), [
            'entity_id' => $hold->id, 'name' => 'x', 'direction' => 'out', 'action' => 'expense', 'category_id' => $this->account($hold, '4200')->id,
            'auto_post' => false, 'priority' => 10, 'is_active' => true,
        ])->assertSessionHasErrors('category_id');
    }
}
