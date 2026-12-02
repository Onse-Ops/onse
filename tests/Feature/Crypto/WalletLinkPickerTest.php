<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Enums\SystemRole;
use App\Ledger\EntryChanges;
use App\Ledger\Operations\RecordTransfer;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;

class WalletLinkPickerTest extends CryptoTestCase
{
    private Wallet $treasury;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rate('USDT', '0.9', '2026-01-15');
        $this->rate('USD', '0.92', '2026-01-15');
        $this->rate('USDT', '0.9', '2026-01-05');
        $this->rate('USD', '0.92', '2026-01-05');
        $this->treasury = $this->wallet($this->entity());
        $this->chain->add($this->treasury, 'USDT', $this->transfer('0xtopup', self::WALLET, self::VENDOR, '308'));
        app(SyncWallet::class)->handle($this->treasury);
    }

    private function topUp(User $user, string $usdt, string $date, bool $post): JournalEntry
    {
        $hold = $this->treasury->entity;
        $card = $this->moneyAccount($hold, 'USD', name: 'Card '.$usdt.$date);

        return app(RecordTransfer::class)->handle([
            'entity_id' => $hold->id, 'date' => $date,
            'from_account_id' => $this->token($this->treasury, 'USDT')->money_account_id, 'to_account_id' => $card->id,
            'amount_from' => $usdt, 'amount_to' => '290', 'description' => "Top-up {$usdt} {$date}",
        ], $user, $post);
    }

    public function test_the_picker_offers_only_entries_that_book_this_transfer(): void
    {
        $owner = $this->owner();
        $far = $this->topUp($owner, '308', '2026-01-10', true);
        $near = $this->topUp($owner, '308', '2026-01-16', false);   // a draft
        $this->topUp($owner, '300', '2026-01-15', true);            // wrong amount
        $reversed = $this->topUp($owner, '308', '2026-01-15', true);
        app(EntryChanges::class)->reverse($reversed, null, $owner);
        $tx = WalletTransaction::query()->sole();

        $this->actingAs($owner)->getJson(route('finance.wallets.inbox.link-candidates', $tx))->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.id', $near->id)->assertJsonPath('0.draft', true)
            ->assertJsonPath('1.id', $far->id)->assertJsonPath('1.draft', false);

        $this->actingAs($this->userWithRole(SystemRole::Auditor))->getJson(route('finance.wallets.inbox.link-candidates', $tx))->assertForbidden();
    }

    public function test_linking_a_draft_posts_it(): void
    {
        $owner = $this->owner();
        $draft = $this->topUp($owner, '308', '2026-01-15', false);
        $wrong = $this->topUp($owner, '300', '2026-01-15', false);
        $tx = WalletTransaction::query()->sole();

        // A draft of another amount is refused and stays a draft.
        $this->actingAs($owner)->post(route('finance.wallets.inbox.categorise', $tx), ['action' => 'link', 'journal_entry_id' => $wrong->id])
            ->assertSessionHasErrors('journal_entry_id');
        $this->assertFalse($wrong->fresh()->isPosted());

        $this->actingAs($owner)->post(route('finance.wallets.inbox.categorise', $tx), ['action' => 'link', 'journal_entry_id' => $draft->id])
            ->assertSessionHasNoErrors();
        $this->assertTrue($draft->fresh()->isPosted());
        $this->assertSame($draft->id, $tx->fresh()->journal_entry_id);

        // Once claimed, it is no longer offered.
        $this->chain->add($this->treasury, 'USDT', $this->transfer('0xagain', self::WALLET, self::VENDOR, '308', log: 5));
        app(SyncWallet::class)->handle($this->treasury);
        $again = WalletTransaction::query()->where('tx_hash', '0xagain')->sole();
        $this->actingAs($owner)->getJson(route('finance.wallets.inbox.link-candidates', $again))->assertJsonCount(0);
    }
}
