<?php

namespace Tests\Feature\Crypto;

use App\Crypto\SyncWallet;
use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Operations\RecordCashflow;
use App\Models\GlAccount;
use App\Models\PaymentCard;
use App\Models\WalletTransaction;

class MoveWalletTest extends CryptoTestCase
{
    public function test_an_unbooked_wallet_moves_with_its_accounts_and_inbox(): void
    {
        $wrong = $this->entity('WRONG');
        $right = $this->entity('RIGHT');
        $wallet = $this->wallet($wrong);
        $this->chain->add($wallet, 'USDT', $this->transfer('0xa', self::OTHER, self::WALLET, '100'));
        app(SyncWallet::class)->handle($wallet);
        $oldGl = $wallet->tokens->map(fn ($t) => $t->moneyAccount->gl_account_id)->all();

        $card = PaymentCard::query()->create(['entity_id' => $wrong->id, 'label' => 'Crypto card', 'last4' => '4242', 'expires_on' => '2030-01-31', 'money_account_id' => $wallet->tokens->first()->money_account_id]);

        $this->actingAs($this->owner());
        $this->get(route('finance.wallets.edit', $wallet))->assertInertia(fn ($p) => $p->where('moveBlocker', null));
        $this->post(route('finance.wallets.move', $wallet), ['entity_id' => $right->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $wallet->refresh()->load('tokens.moneyAccount.glAccount');
        $this->assertSame($right->id, $wallet->entity_id);
        foreach ($wallet->tokens as $token) {
            $this->assertSame($right->id, $token->moneyAccount->entity_id);
            $this->assertSame($right->id, $token->moneyAccount->glAccount->entity_id);
            $this->assertSame('crypto_assets', $token->moneyAccount->glAccount->parent->system_key);
        }
        $this->assertSame(0, GlAccount::query()->whereIn('id', $oldGl)->count());
        $this->assertSame(1, WalletTransaction::query()->where('wallet_id', $wallet->id)->where('status', WalletTransaction::PENDING)->count());
        $this->assertDatabaseHas('activity_log', ['event' => 'wallet_moved']);
        // A card stays with its company, so it no longer draws on the wallet.
        $this->assertNull($card->fresh()->money_account_id);

        // Moving to the entity it already belongs to is refused.
        $this->post(route('finance.wallets.move', $wallet), ['entity_id' => $right->id])->assertSessionHasErrors('entity_id');
    }

    public function test_a_wallet_with_entries_in_the_books_stays(): void
    {
        $wrong = $this->entity('WRONG');
        $right = $this->entity('RIGHT');
        $wallet = $this->wallet($wrong);
        $this->rate('USDT', '0.9');
        $money = $this->token($wallet, 'USDT')->moneyAccount;
        app(RecordCashflow::class)->handle(JournalType::Income, [
            'entity_id' => $wrong->id, 'date' => '2026-01-15', 'money_account_id' => $money->id,
            'category_id' => $this->account($wrong, '3150')->id, 'amount' => '100', 'description' => 'Owner money',
        ], $this->owner(), post: false);

        $this->actingAs($this->owner());
        $this->get(route('finance.wallets.edit', $wallet))->assertInertia(fn ($p) => $p->whereType('moveBlocker', 'string'));
        $this->post(route('finance.wallets.move', $wallet), ['entity_id' => $right->id])->assertSessionHasErrors('entity_id');
        $this->assertSame($wrong->id, $wallet->fresh()->entity_id);
    }

    public function test_moving_needs_wallet_rights_in_both_entities(): void
    {
        $wrong = $this->entity('WRONG');
        $right = $this->entity('RIGHT');
        $wallet = $this->wallet($wrong);

        $this->actingAs($this->userWithRole(SystemRole::Finance, $wrong));
        $this->post(route('finance.wallets.move', $wallet), ['entity_id' => $right->id])->assertForbidden();

        $this->actingAs($this->userWithRole(SystemRole::Finance, $right));
        $this->post(route('finance.wallets.move', $wallet), ['entity_id' => $right->id])->assertForbidden();
        $this->assertSame($wrong->id, $wallet->fresh()->entity_id);
    }
}
