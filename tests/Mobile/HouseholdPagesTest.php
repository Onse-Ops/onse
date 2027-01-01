<?php

namespace Tests\Mobile;

use App\Models\GlAccount;
use App\Models\MoneyAccount;
use Database\Seeders\DatabaseSeeder;
use Tests\Feature\Household\HouseholdTestCase;

class HouseholdPagesTest extends HouseholdTestCase
{
    use SavesPages;

    public function test_pages_are_saved(): void
    {
        config(['onse.seed_demo_data' => true]);
        $this->seed(DatabaseSeeder::class);
        $this->draft();
        $this->savePages('household');
    }

    /** Opens only entries made by a posting rule, an accountant's tool. */
    protected function notHere(): array
    {
        return ['finance.rules.entries.edit'];
    }

    private function draft(): void
    {
        $account = MoneyAccount::query()->where('currency_code', 'EUR')->firstOrFail();
        $this->actingAs($this->theOwner())->post(route('finance.transactions.store', 'expense'), [
            'entity_id' => $account->entity_id, 'date' => now()->toDateString(), 'money_account_id' => $account->id,
            'category_id' => GlAccount::query()->where('entity_id', $account->entity_id)->where('code', '5010')->value('id'),
            'amount' => '900', 'description' => 'Rent', 'post' => false,
        ])->assertSessionHasNoErrors();
    }
}
