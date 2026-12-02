<?php

namespace Tests\Feature\Crypto;

use App\Crypto\CategoriseTransaction;
use App\Crypto\SyncWallet;
use App\Enums\SystemRole;
use App\Ledger\Operations\RecordTransfer;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;

class DraftReviewTest extends CryptoTestCase
{
    private Entity $hold;

    private Wallet $wallet;

    private MoneyAccount $card;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rate('USDT', '0.9', '2026-01-15');
        $this->rate('USD', '0.92', '2026-01-15');
        $this->hold = $this->entity();
        $this->wallet = $this->wallet($this->hold);
        $this->card = $this->moneyAccount($this->hold, 'USD', name: 'Card');
        // The wallet saw 800 USDT leave on the 15th.
        $this->chain->add($this->wallet, 'USDT', $this->transfer('0xtopup', self::WALLET, self::VENDOR, '800'));
        app(SyncWallet::class)->handle($this->wallet);
    }

    /** A card top-up drafted from a statement: 800 USDT out of the wallet, 761.90 USD onto the card. */
    private function topUp(User $user, string $date = '2026-01-16', string $usdt = '800'): JournalEntry
    {
        return app(RecordTransfer::class)->handle([
            'entity_id' => $this->hold->id, 'date' => $date,
            'from_account_id' => $this->token($this->wallet, 'USDT')->money_account_id, 'to_account_id' => $this->card->id,
            'amount_from' => $usdt, 'amount_to' => '761.90', 'description' => 'Card top-up',
        ], $user, false);
    }

    public function test_drafts_are_listed_with_their_matching_wallet_transfer(): void
    {
        $owner = $this->owner();
        $draft = $this->topUp($owner);
        $other = $this->topUp($owner, usdt: '50');
        $tooFar = $this->topUp($owner, date: '2026-01-20');

        $this->actingAs($owner)->get(route('finance.drafts.index'))->assertInertia(fn ($p) => $p
            ->component('finance/drafts')
            ->has('entries.data', 3)
            ->where('entries.data.0.id', $draft->id)
            ->where('entries.data.0.match.id', WalletTransaction::query()->sole()->id)
            ->where('entries.data.1.id', $other->id)
            ->where('entries.data.1.match', null)
            ->where('entries.data.2.id', $tooFar->id)
            ->where('entries.data.2.match', null)
            ->has('entries.data.0.lines', 3));

        // Drafts wait in the inbox.
        $this->actingAs($owner)->get(route('finance.drafts.index'))->assertInertia(fn ($p) => $p->where('inboxCount', 4));
    }

    public function test_bulk_post_links_the_matched_transfer(): void
    {
        $owner = $this->owner();
        $draft = $this->topUp($owner);
        $plain = $this->topUp($owner, usdt: '50');
        $tx = WalletTransaction::query()->sole();

        $this->actingAs($owner)->post(route('finance.drafts.bulk'), [
            'action' => 'post', 'ids' => [$draft->id, $plain->id], 'links' => [$draft->id => $tx->id],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($draft->fresh()->isPosted());
        $this->assertTrue($plain->fresh()->isPosted());
        $this->assertSame(WalletTransaction::CATEGORISED, $tx->fresh()->status);
        $this->assertSame($draft->id, $tx->fresh()->journal_entry_id);

        // The entry page shows the transfer; one booked by hand says it is unmatched.
        $this->actingAs($owner)->get(route('finance.transactions.show', $draft))->assertInertia(fn ($p) => $p->where('onchain.transfers.0.id', $tx->id)->where('onchain.unmatched', []));
        $this->actingAs($owner)->get(route('finance.transactions.show', $plain))->assertInertia(fn ($p) => $p->where('onchain.transfers', [])->where('onchain.unmatched.0', 'Treasury · USDT (Ethereum)'));
    }

    public function test_a_failed_link_leaves_the_draft_unposted(): void
    {
        $owner = $this->owner();
        $wrong = $this->topUp($owner, usdt: '50');
        $tx = WalletTransaction::query()->sole();

        $this->actingAs($owner)->post(route('finance.drafts.bulk'), [
            'action' => 'post', 'ids' => [$wrong->id], 'links' => [$wrong->id => $tx->id],
        ])->assertSessionHasNoErrors();

        $this->assertFalse($wrong->fresh()->isPosted());
        $this->assertSame(WalletTransaction::PENDING, $tx->fresh()->status);
    }

    public function test_bulk_delete_skips_wallet_drafts_and_respects_permissions(): void
    {
        $owner = $this->owner();
        $draft = $this->topUp($owner);
        $fromWallet = app(CategoriseTransaction::class)->handle(WalletTransaction::query()->sole(), 'expense', ['category_id' => $this->account($this->hold, '6400')->id], $owner, post: false);

        $this->actingAs($this->userWithRole(SystemRole::Auditor))->post(route('finance.drafts.bulk'), ['action' => 'delete', 'ids' => [$draft->id]]);
        $this->assertNotNull($draft->fresh());

        $this->actingAs($owner)->post(route('finance.drafts.bulk'), ['action' => 'delete', 'ids' => [$draft->id, $fromWallet->id]])->assertSessionHasNoErrors();
        $this->assertNull($draft->fresh());
        $this->assertNotNull($fromWallet->fresh());
    }

    public function test_editing_from_the_drafts_list_returns_to_it(): void
    {
        $owner = $this->owner();
        $draft = $this->topUp($owner);

        $this->actingAs($owner)->get(route('finance.transactions.edit', [$draft, 'back' => 'drafts']))->assertInertia(fn ($p) => $p->where('back', 'drafts'));
        $this->actingAs($owner)->put(route('finance.transactions.update', [$draft, 'back' => 'drafts']), [
            'entity_id' => $this->hold->id, 'date' => '2026-01-16',
            'from_account_id' => $this->token($this->wallet, 'USDT')->money_account_id, 'to_account_id' => $this->card->id,
            'amount_from' => '800', 'amount_to' => '762', 'description' => 'Card top-up',
        ])->assertRedirect(route('finance.drafts.index'));
    }
}
