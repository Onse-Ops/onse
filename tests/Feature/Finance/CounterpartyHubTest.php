<?php

namespace Tests\Feature\Finance;

use App\Invoicing\Invoices;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/** A counterparty's page: money with them per company and in total, scoped to what the viewer reads. */
class CounterpartyHubTest extends LedgerTestCase
{
    private Entity $alpha;

    private Entity $beta;

    private Counterparty $acme;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alpha = $this->entity('ALPHA');
        $this->beta = $this->entity('BETA');
        $this->acme = Counterparty::query()->create(['name' => 'Acme BV', 'kind' => 'both']);
        $this->owner = $this->owner();
    }

    /** @param  array<string, mixed>  $over */
    private function invoice(Entity $entity, string $kind, string $price, array $over = [], bool $issue = true): Invoice
    {
        $invoices = app(Invoices::class);
        $draft = $invoices->saveDraft([
            'entity_id' => $entity->id, 'kind' => $kind, 'counterparty_id' => $this->acme->id, 'currency_code' => 'EUR',
            'issue_date' => today()->subDays(40)->toDateString(), 'due_date' => today()->subDays(10)->toDateString(),
            'lines' => [['description' => 'Work', 'quantity' => '1', 'unit_price' => $price, 'gl_account_id' => $this->account($entity, $kind === 'sales' ? '4200' : '6400')->id, 'tax_rate_id' => null]],
            ...$over,
        ], $this->owner);

        return $issue ? $invoices->issue($draft, $this->owner) : $draft;
    }

    public function test_figures_in_total_and_per_company(): void
    {
        // Overdue sale in Alpha, a bill not yet due in Beta, a draft that doesn't count.
        $this->invoice($this->alpha, 'sales', '1000');
        $this->invoice($this->beta, 'purchase', '300', ['due_date' => today()->addDays(20)->toDateString()]);
        $this->invoice($this->alpha, 'sales', '999', issue: false);
        // Long ago: open, but not in the last 12 months.
        $this->invoice($this->alpha, 'sales', '50', ['issue_date' => today()->subMonths(14)->toDateString(), 'due_date' => today()->subMonths(13)->toDateString()]);

        $this->actingAs($this->owner)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $page) => $page
                ->where('finance.currency', 'EUR')
                ->where('finance.totals.receivable', '1050')
                ->where('finance.totals.overdueReceivable', '1050')
                ->where('finance.totals.payable', '300')
                ->where('finance.totals.overduePayable', '0')
                ->where('finance.totals.invoiced12m', '1000')
                ->where('finance.totals.billed12m', '300')
                ->has('finance.perEntity', 2)
                ->where('finance.perEntity.0.entity.code', 'ALPHA')
                ->where('finance.perEntity.1.payable', '300')
                ->has('finance.invoices', 4)
                ->where('finance.missingRates', [])
                // Issuing books lines naming them.
                // One row per issued invoice or bill, not one per line.
                ->where('finance.transactionCount', 3)
                ->has('finance.transactions', 3)
                ->where('finance.invoiceCount', 4)
                ->whereNot('finance.lastActivity', null));
    }

    public function test_only_companies_where_the_viewer_reads_finances_count(): void
    {
        $this->invoice($this->alpha, 'sales', '1000');
        $this->invoice($this->beta, 'purchase', '300');

        $role = Role::create(['name' => 'alpha-finance', 'label' => 'alpha-finance']);
        $role->syncPermissions(['finance.view']);
        $alphaOnly = User::factory()->withRole($role, $this->alpha)->create();

        $this->actingAs($alphaOnly)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $page) => $page
                ->where('finance.totals.receivable', '1000')
                ->where('finance.totals.payable', '0')
                ->has('finance.perEntity', 1)
                ->has('finance.invoices', 1)
                ->where('finance.transactions', fn ($lines) => collect($lines)->every(fn ($l) => $l['entity'] === 'ALPHA')));

        // Contracts only: no money at all.
        $legal = Role::create(['name' => 'legal', 'label' => 'legal']);
        $legal->syncPermissions(['agreements.manage']);
        $this->actingAs(User::factory()->withRole($legal, $this->alpha)->create())->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $page) => $page->where('finance', null));
    }

    public function test_a_cancelled_invoice_and_its_credit_note_net_to_nothing(): void
    {
        $this->invoice($this->alpha, 'sales', '1000');
        $cancelled = $this->invoice($this->alpha, 'sales', '400');
        app(Invoices::class)->cancel($cancelled, $this->owner);
        $bill = $this->invoice($this->alpha, 'purchase', '300');
        app(Invoices::class)->cancel($bill, $this->owner);

        $this->actingAs($this->owner)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $page) => $page
                ->where('finance.totals.invoiced12m', '1000')
                ->where('finance.totals.billed12m', '0')
                ->where('finance.totals.receivable', '1000')
                ->where('finance.overdueCount', 1));
    }

    public function test_a_currency_without_a_rate_is_named_not_guessed(): void
    {
        $this->invoice($this->alpha, 'sales', '100', ['currency_code' => 'USD', 'rate' => '0.9']);
        $this->invoice($this->alpha, 'sales', '200');

        $this->actingAs($this->owner)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $page) => $page
                ->where('finance.totals.receivable', '200')
                ->where('finance.missingRates', ['USD']));
    }
}
