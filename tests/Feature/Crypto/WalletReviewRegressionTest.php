<?php

namespace Tests\Feature\Crypto;

use App\Crypto\CategoriseTransaction;
use App\Crypto\Clients\EtherscanClient;
use App\Crypto\SyncWallet;
use App\Enums\JournalType;
use App\Enums\MoneyAccountType;
use App\Ledger\Operations\RecordCashflow;
use App\Models\JournalEntry;
use App\Models\WalletRule;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Regression tests from the Phase 3 code review.
 */
class WalletReviewRegressionTest extends CryptoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->rate('USDT', '0.9', '2026-01-15');
        $this->rate('ETH', '3000', '2026-01-15');
    }

    public function test_rules_never_book_an_own_wallet_transfer_that_is_waiting_for_its_other_side(): void
    {
        $hold = $this->entity();
        $a = $this->wallet($hold, self::WALLET, label: 'A');
        $b = $this->wallet($hold, self::OTHER, label: 'B');
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'All out', 'direction' => 'out', 'action' => 'expense', 'category_id' => $this->account($hold, '6400')->id, 'auto_post' => true]);
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'All in', 'direction' => 'in', 'action' => 'income', 'category_id' => $this->account($hold, '4200')->id, 'auto_post' => true]);
        $this->chain->add($a, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '100', log: 1));
        $this->chain->add($b, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '100', log: 1));

        app(SyncWallet::class)->handle($a);
        $this->assertSame(0, JournalEntry::query()->count(), 'no expense while waiting');

        app(SyncWallet::class)->handle($b);
        $this->assertSame(['transfer'], JournalEntry::query()->pluck('type')->map->value->all());
    }

    public function test_auto_matched_transfer_books_the_senders_gas(): void
    {
        $hold = $this->entity();
        $a = $this->wallet($hold, self::WALLET, label: 'A');
        $b = $this->wallet($hold, self::OTHER, label: 'B');
        $this->chain->add($a, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '100', log: 1));
        $this->chain->add($a, 'native', $this->transfer('0xmove', self::WALLET, '0xdac17f958d2ee523a2206206994597c13d831ec7', '0', fee: '0.001'));
        $this->chain->add($b, 'USDT', $this->transfer('0xmove', self::WALLET, self::OTHER, '100', log: 1));

        app(SyncWallet::class)->handle($b); // receiving side first
        app(SyncWallet::class)->handle($a);

        $entry = JournalEntry::query()->where('type', 'transfer')->sole();
        $this->assertTrue($entry->lines()->whereHas('account', fn ($q) => $q->where('code', '6810'))->exists());
        $this->assertSame(0, WalletTransaction::query()->pending()->count());
    }

    public function test_manual_receiving_side_transfer_books_the_senders_gas(): void
    {
        $hold = $this->entity();
        $a = $this->wallet($hold, self::WALLET, label: 'A');
        $b = $this->wallet($hold, self::OTHER, label: 'B');
        $item = fn ($wallet, string $token, string $direction, string $amount, ?string $fee = null) => WalletTransaction::query()->create([
            'wallet_id' => $wallet->id, 'wallet_token_id' => $this->token($wallet, $token)->id, 'tx_hash' => '0xmove', 'log_index' => $token === 'native' ? 0 : 1,
            'occurred_at' => '2026-01-15 12:00:00', 'direction' => $direction, 'from_address' => self::WALLET, 'to_address' => self::OTHER,
            'amount' => $amount, 'currency_code' => $this->token($wallet, $token)->currency_code, 'fee_amount' => $fee, 'fee_currency' => $fee ? 'ETH' : null,
        ]);
        $item($a, 'USDT', 'out', '100');
        $item($a, 'native', 'out', '0', '0.001');
        $incoming = $item($b, 'USDT', 'in', '100');

        $entry = app(CategoriseTransaction::class)->handle($incoming, 'transfer', ['money_account_id' => $this->token($a, 'USDT')->money_account_id], $this->owner(), post: true);

        $this->assertTrue($entry->lines()->whereHas('account', fn ($q) => $q->where('code', '6810'))->exists(), 'sender gas booked');
        $this->assertSame(0, WalletTransaction::query()->pending()->count());
    }

    public function test_self_transfer_gas_can_be_booked(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->chain->add($wallet, 'native', $this->transfer('0xself', self::WALLET, self::WALLET, '1', fee: '0.0002'));
        app(SyncWallet::class)->handle($wallet);
        $tx = WalletTransaction::query()->sole();
        $this->assertSame('self', $tx->direction);

        $entry = app(CategoriseTransaction::class)->handle($tx, 'fee', [], $this->owner(), post: true);

        $this->assertSame(2, $entry->lines()->count());
        $this->assertSame(0, BigDecimal::of($entry->lines()->first()->amount)->compareTo('0.0002'));
    }

    public function test_rules_with_the_wrong_direction_do_not_block_later_rules(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'Vendor out', 'direction' => 'any', 'counterparty_address' => self::VENDOR, 'action' => 'expense', 'category_id' => $this->account($hold, '6400')->id, 'auto_post' => true, 'priority' => 10]);
        WalletRule::query()->create(['entity_id' => $hold->id, 'name' => 'Vendor refund', 'direction' => 'in', 'counterparty_address' => self::VENDOR, 'action' => 'income', 'category_id' => $this->account($hold, '4900')->id, 'auto_post' => true, 'priority' => 20]);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xrefund', self::VENDOR, self::WALLET, '15'));

        app(SyncWallet::class)->handle($wallet);

        $this->assertSame('Vendor refund', WalletTransaction::query()->sole()->rule->name);
    }

    public function test_intercompany_with_full_precision_amount_and_mirror_resolution(): void
    {
        $hold = $this->entity('HOLD');
        $ops = $this->entity('OPS');
        $sender = $this->wallet($hold, self::WALLET);
        $receiver = $this->wallet($ops, self::OTHER, label: 'Ops');
        $this->chain->add($sender, 'native', $this->transfer('0xic', self::WALLET, self::OTHER, '0.123456789012345678', fee: '0.0001'));
        $this->chain->add($receiver, 'native', $this->transfer('0xic', self::WALLET, self::OTHER, '0.123456789012345678'));
        app(SyncWallet::class)->handle($sender);
        app(SyncWallet::class)->handle($receiver);

        $out = WalletTransaction::query()->where('direction', 'out')->sole();
        $a = app(CategoriseTransaction::class)->handle($out, 'intercompany', ['money_account_id' => $this->token($receiver, 'native')->money_account_id], $this->owner(), post: true);

        // SQLite stores numerics as floats; Postgres keeps all 18 places.
        $places = DB::getDriverName() === 'pgsql' ? 18 : 12;
        $this->assertSame(
            (string) BigDecimal::of('0.123456789012345678')->toScale($places, RoundingMode::HalfUp),
            (string) BigDecimal::of($a->lines()->first()->amount)->toScale($places, RoundingMode::HalfUp),
        );
        $this->assertSame(0, WalletTransaction::query()->pending()->count(), "the receiver's item is the B side");
        $this->assertSame($a->sibling()->id, WalletTransaction::query()->where('direction', 'in')->value('journal_entry_id'));
    }

    public function test_opening_balance_ignores_pending_items(): void
    {
        $hold = $this->entity();
        $wallet = $this->wallet($hold);
        $this->rate('USDT', '0.9', '2025-12-31');
        // 1 000 held before tracking; 200 received after, still pending.
        $this->chain->add($wallet, 'USDT', $this->transfer('0xin', self::VENDOR, self::WALLET, '200'));
        $this->chain->balances[self::WALLET.'|USDT'] = '1200';
        app(SyncWallet::class)->handle($wallet);

        $this->actingAs($this->owner())->post(route('finance.wallets.opening', [$wallet, $this->token($wallet, 'USDT')]))->assertSessionHasNoErrors();

        $opening = JournalEntry::query()->where('type', 'opening_balance')->sole();
        $this->assertSame(0, BigDecimal::of($opening->lines()->first()->amount)->compareTo('1000'));
    }

    public function test_etherscan_internal_calls_in_one_transaction_are_kept_apart(): void
    {
        config(['crypto.providers.etherscan.key' => 'test']);
        $wallet = $this->wallet($this->entity());
        $w = self::WALLET;
        Http::fake(function ($request) use ($w) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return Http::response(['status' => '1', 'message' => 'OK', 'result' => match ($q['action'] ?? '') {
                'getblocknobytime' => '1',
                'txlistinternal' => [
                    ['hash' => '0xpay', 'blockNumber' => '5', 'timeStamp' => '1768000000', 'from' => '0x7777777777777777777777777777777777777777', 'to' => $w, 'value' => '1000000000000000000', 'isError' => '0', 'traceId' => '0_1'],
                    ['hash' => '0xpay', 'blockNumber' => '5', 'timeStamp' => '1768000000', 'from' => '0x7777777777777777777777777777777777777777', 'to' => $w, 'value' => '1000000000000000000', 'isError' => '0', 'traceId' => '0_2'],
                ],
                default => [],
            }]);
        });

        $transfers = app(EtherscanClient::class)->transfers($wallet, $this->token($wallet, 'native'));

        $this->assertCount(2, $transfers);
        $this->assertNotSame($transfers[0]->logIndex, $transfers[1]->logIndex);
    }

    public function test_crypto_amounts_keep_full_precision_in_manual_forms(): void
    {
        $hold = $this->entity();
        $wallet = $this->moneyAccount($hold, 'USDT', MoneyAccountType::CryptoWallet);

        $entry = app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $wallet->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '10.000000000000000001', 'description' => 'x',
        ], $this->owner(), post: false);

        $this->assertSame('10.000000000000000001', $entry->meta['amount']);
    }
}
