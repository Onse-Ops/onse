<?php

namespace Tests\Mobile;

use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\Person;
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
        Person::factory()->create();
        $this->bankLines(MoneyAccount::query()->where('currency_code', 'EUR')->firstOrFail());
        $this->savePages('household');
    }

    public function test_the_setup_is_saved(): void
    {
        $owner = $this->theOwner();
        $this->save('household', ['setup.books' => route('setup.show')], $owner, 'setup-books');
        $this->actingAs($owner->fresh())->post(route('setup.books'), ['name' => 'Our home', 'currency' => 'EUR', 'locale' => 'ru'])->assertSessionHasNoErrors();
        $this->save('household', [
            'setup.accounts' => route('setup.show', 'accounts'),
            'setup.crypto' => route('setup.show', 'crypto'),
            'setup.people' => route('setup.show', 'people'),
        ], $owner, 'setup');
    }

    /** Opens only entries made by a posting rule, an accountant's tool. */
    protected function notHere(): array
    {
        return ['finance.rules.entries.edit', 'finance.transactions.create.manual'];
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
