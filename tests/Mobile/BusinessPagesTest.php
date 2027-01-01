<?php

namespace Tests\Mobile;

use App\Enums\JournalType;
use App\Models\Agreement;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PostingRule;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessPagesTest extends TestCase
{
    use RefreshDatabase, SavesPages;

    public function test_pages_are_saved(): void
    {
        config(['onse.seed_demo_data' => true, 'onse.admin.email' => 'owner@example.com']);
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::query()->owners()->firstOrFail());
        $entity = Entity::query()->firstOrFail();
        $invoice = $this->invoice($entity, 'sales', '4200', true);
        $draft = $this->invoice($entity, 'sales', '4200', false);
        $this->invoice($entity, 'purchase', '6800', true);
        $rule = $this->ruleWithDraft($entity);

        $this->savePages('business', [
            'invoice' => $invoice->id,
            'agreement' => $this->agreement($entity)->id,
            'rule' => $rule->id,
        ], [
            'finance.invoices.edit' => ['invoice' => $draft->id],
            'finance.rules.entries.edit' => ['entry' => (int) JournalEntry::query()->where('type', JournalType::Rule)->value('id')],
        ]);
    }

    private function account(Entity $entity, string $code): int
    {
        return (int) $entity->glAccounts()->where('code', $code)->sole()->id;
    }

    private function counterparty(): Counterparty
    {
        return Counterparty::query()->firstOrCreate(['name' => 'Northern Lights Consulting and Partners'], ['kind' => 'customer', 'country' => 'US', 'email' => 'ap@example.com']);
    }

    private function invoice(Entity $entity, string $kind, string $category, bool $issue): Invoice
    {
        $this->post(route('finance.invoices.store'), [
            'entity_id' => $entity->id, 'kind' => $kind, 'counterparty_id' => $this->counterparty()->id, 'supplier_number' => 'NL-2026-000118',
            'currency_code' => 'EUR', 'issue_date' => now()->toDateString(), 'due_date' => now()->addDays(14)->toDateString(), 'issue' => $issue,
            'lines' => [['description' => 'Consulting on the yearly report, second part', 'quantity' => '12.5', 'unit_price' => '12500', 'gl_account_id' => $this->account($entity, $category), 'tax_rate_id' => null]],
        ])->assertSessionHasNoErrors();

        return Invoice::query()->latest('id')->firstOrFail();
    }

    private function agreement(Entity $entity): Agreement
    {
        $agreement = Agreement::query()->create([
            'entity_id' => $entity->id, 'counterparty_id' => $this->counterparty()->id, 'type' => 'other', 'title' => 'Consulting agreement for the yearly report',
            'status' => 'draft', 'body_html' => '<h1>Agreement</h1><p>'.str_repeat('The parties agree on the following terms. ', 20).'</p>',
        ]);
        $agreement->signers()->create(['role' => 'counterparty', 'name' => 'Alexandra Featherstone-Hawthorne', 'email' => 'alexandra.featherstone@example.com', 'position' => 1]);

        return $agreement;
    }

    private function ruleWithDraft(Entity $entity): PostingRule
    {
        $line = fn (string $side, string $code): array => ['side' => $side, 'account' => (string) $this->account($entity, $code), 'amount' => 'amount', 'currency' => '', 'rate' => '', 'counterparty' => '', 'description' => ''];
        $this->post(route('finance.rules.store'), ['entity_id' => $entity->id, 'name' => 'Card processor payout', 'definition' => [
            'description' => '',
            'fields' => [['key' => 'amount', 'label' => 'Amount', 'kind' => 'amount', 'required' => true, 'currency' => '', 'help' => '']],
            'lines' => [$line('debit', '6800'), $line('credit', '2100')],
        ]])->assertSessionHasNoErrors();
        $rule = PostingRule::query()->sole();
        $this->post(route('finance.rules.entries.store', $rule), ['version_id' => $rule->current()->id, 'date' => now()->toDateString(), 'values' => ['amount' => '10'], 'post' => false])
            ->assertSessionHasNoErrors();

        return $rule;
    }
}
