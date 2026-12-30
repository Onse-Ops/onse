<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\GlAccount;
use App\Models\JournalEntry;

class MoneyAccountCorrectionsTest extends LedgerTestCase
{
    public function test_the_currency_can_be_corrected_until_the_account_is_used(): void
    {
        $hold = $this->entity();
        $card = $this->moneyAccount($hold, 'EUR', name: 'Card');
        $finance = $this->userWithRole(SystemRole::Finance);
        $this->actingAs($finance);

        $this->get(route('finance.money-accounts.edit', $card))->assertInertia(fn ($p) => $p->where('account.currencyEditable', true));

        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card', 'currency_code' => 'USD'])->assertSessionHasNoErrors();
        $card->refresh()->load('glAccount');
        $this->assertSame('USD', $card->currency_code);
        $this->assertSame('USD', $card->glAccount->currency_code);
        $this->assertSame('Card (USD)', $card->glAccount->name);

        // Once something is booked to it (a draft is enough), the currency stays.
        $this->rate('USD', '0.92');
        $this->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $card->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '10', 'description' => 'Netlify',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, JournalEntry::query()->count());

        $this->get(route('finance.money-accounts.edit', $card))->assertInertia(fn ($p) => $p->where('account.currencyEditable', false));
        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card', 'currency_code' => 'EUR'])->assertSessionHasErrors('currency_code');
        $this->assertSame('USD', $card->fresh()->currency_code);

        // Other fields still save, with or without the unchanged currency.
        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card *5409', 'currency_code' => 'USD'])->assertSessionHasNoErrors();
        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card *5409', 'notes' => 'old'])->assertSessionHasNoErrors();
        $this->assertSame('old', $card->fresh()->notes);
        // The GL account (shown in journals) follows the new name.
        $this->assertSame('Card *5409 (USD)', $card->fresh()->glAccount->name);
    }

    public function test_an_unused_account_can_change_type_or_be_deleted(): void
    {
        $hold = $this->entity();
        $card = $this->moneyAccount($hold, 'EUR', name: 'Card *3078');
        $this->actingAs($this->userWithRole(SystemRole::Finance));

        $this->get(route('finance.money-accounts.edit', $card))->assertInertia(fn ($p) => $p
            ->where('account.types', ['bank', 'card', 'cash', 'payment_provider'])->where('account.deletable', true));

        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card *3078', 'type' => 'card'])->assertSessionHasNoErrors();
        $this->assertSame('card', $card->fresh()->type->value);
        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card *3078', 'type' => 'personal'])->assertSessionHasErrors('type');
        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card *3078', 'type' => 'crypto_wallet'])->assertSessionHasErrors('type');

        $gl = $card->gl_account_id;
        $this->delete(route('finance.money-accounts.destroy', $card))->assertSessionHasNoErrors()->assertRedirect(route('finance.money-accounts.index'));
        $this->assertNull($card->fresh());
        $this->assertNull(GlAccount::query()->find($gl));
    }

    public function test_a_used_account_keeps_its_type_and_cannot_be_deleted(): void
    {
        $hold = $this->entity();
        $card = $this->moneyAccount($hold, 'EUR', name: 'Card');
        $this->actingAs($this->userWithRole(SystemRole::Finance));
        $this->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $hold->id, 'date' => '2026-01-15', 'money_account_id' => $card->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '10', 'description' => 'Netlify',
        ])->assertSessionHasNoErrors();

        $this->get(route('finance.money-accounts.edit', $card))->assertInertia(fn ($p) => $p->where('account.types', ['bank'])->where('account.deletable', false));
        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card', 'type' => 'card'])->assertSessionHasErrors('type');
        $this->delete(route('finance.money-accounts.destroy', $card))->assertSessionHasErrors('account');
        $this->assertNotNull($card->fresh());

        // Saving with its own type is fine.
        $this->put(route('finance.money-accounts.update', $card), ['name' => 'Card 2', 'type' => 'bank'])->assertSessionHasNoErrors();
    }

    public function test_the_list_counts_posted_transactions_and_keeps_archived_accounts_apart(): void
    {
        $hold = $this->entity();
        $bank = $this->moneyAccount($hold, 'EUR', name: 'Bank');
        $old = $this->moneyAccount($hold, 'EUR', name: 'Old card');
        $this->actingAs($this->owner());
        $spend = fn (string $date, bool $post) => $this->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $hold->id, 'date' => $date, 'money_account_id' => $bank->id,
            'category_id' => $this->account($hold, '6400')->id, 'amount' => '10', 'description' => 'Hosting', 'post' => $post,
        ])->assertSessionHasNoErrors();
        $spend('2026-01-15', true);
        $spend('2026-02-10', true);
        $spend('2026-03-01', false);   // a draft does not count

        $rows = collect($this->get(route('finance.money-accounts.index'))->assertOk()->inertiaProps('accounts'))->keyBy('name');
        $this->assertSame(2, $rows['Bank']['entries']);
        $this->assertSame('2026-02-10', $rows['Bank']['lastUsed']);
        $this->assertSame(0, $rows['Old card']['entries']);
        $this->assertNull($rows['Old card']['lastUsed']);

        // Archived: out of the main list, still listed under "Archived only".
        $this->post(route('finance.money-accounts.archive', $old))->assertSessionHasNoErrors();
        $this->assertSame(['Bank'], collect($this->get(route('finance.money-accounts.index'))->inertiaProps('accounts'))->pluck('name')->all());
        $this->assertSame(['Old card'], collect($this->get(route('finance.money-accounts.index', ['archived' => 1]))->inertiaProps('accounts'))->pluck('name')->all());
    }
}
