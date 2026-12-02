<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\JournalEntry;

class MoneyAccountCurrencyTest extends LedgerTestCase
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
    }
}
