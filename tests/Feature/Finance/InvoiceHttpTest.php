<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Invoicing\TaxPresets;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Notifications\InvoiceSent;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/** The invoice screens, the PDF, sending and who may do what. */
class InvoiceHttpTest extends LedgerTestCase
{
    private Entity $hold;

    private Counterparty $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hold = $this->entity();
        $this->hold->update(['country' => 'CY', 'legal_name' => 'Hold Ltd', 'address' => '1 Main St, Limassol', 'tax_id' => 'CY10000000X']);
        $this->customer = Counterparty::query()->create(['name' => 'Acme Inc', 'kind' => 'customer', 'country' => 'US', 'email' => 'ap@acme.test']);
    }

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        return [
            'entity_id' => $this->hold->id, 'kind' => 'sales', 'counterparty_id' => $this->customer->id,
            'currency_code' => 'EUR', 'issue_date' => '2026-03-10', 'due_date' => '2026-03-24',
            'lines' => [['description' => 'Retainer — March', 'quantity' => '1', 'unit_price' => '2500', 'gl_account_id' => $this->account($this->hold, '4200')->id, 'tax_rate_id' => null]],
            ...$over,
        ];
    }

    public function test_settings_install_the_usual_rates_of_the_jurisdiction(): void
    {
        $this->actingAs($this->owner());
        $this->get(route('finance.invoices.settings', ['entity' => $this->hold->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->where('entity.next.sales', 'HOLD-'.now()->year.'-0001')->where('entity.presets.0.name', 'VAT 19%'));

        $this->post(route('finance.invoices.tax-rates.presets', $this->hold))->assertSessionHasNoErrors();
        $this->post(route('finance.invoices.tax-rates.presets', $this->hold))->assertSessionHasNoErrors();   // nothing twice
        $this->assertSame(['Outside the EU', 'Reverse charge (EU B2B)', 'VAT 19%', 'VAT exempt'], TaxRate::query()->where('entity_id', $this->hold->id)->orderBy('name')->pluck('name')->all());

        // Offshore and US companies start with "no tax"; rates can be added by hand.
        $bvi = $this->entity('BVI');
        $bvi->update(['country' => 'VG']);
        $this->assertSame(['No tax'], array_column(TaxPresets::for('VG'), 'name'));
        $this->assertSame(['No sales tax'], array_column(TaxPresets::for('US'), 'name'));
        $this->post(route('finance.invoices.tax-rates.store', $bvi), ['name' => 'NY sales tax', 'rate' => '8,875', 'kind' => 'standard'])->assertSessionHasNoErrors();
        $this->assertSame('8.8750', TaxRate::query()->where('entity_id', $bvi->id)->value('rate'));

        $this->put(route('finance.invoices.settings.update', $this->hold), ['prefix' => 'H/', 'due_days' => 30, 'footer' => 'Registered in Cyprus'])->assertSessionHasNoErrors();
        $this->get(route('finance.invoices.settings', ['entity' => $this->hold->id]))->assertInertia(fn ($p) => $p->where('entity.next.sales', 'H/'.now()->year.'-0001'));
    }

    public function test_an_invoice_is_drafted_issued_shown_as_pdf_and_sent(): void
    {
        Notification::fake();
        $this->actingAs($this->owner());
        $bank = $this->moneyAccount($this->hold);
        $bank->update(['identifier' => 'CY17 0020 0128 0000 0012 0052 7600', 'institution' => 'Bank of Cyprus']);

        $this->post(route('finance.invoices.store'), $this->payload(['payment_options' => ['accounts' => [$bank->id], 'wallets' => []]]))->assertSessionHasNoErrors();
        $invoice = Invoice::query()->sole();
        $this->assertTrue($invoice->isDraft());
        $this->get(route('finance.invoices.create', ['kind' => 'purchase']))->assertOk()->assertInertia(fn ($p) => $p->where('navTab', 'bills'));
        $this->get(route('finance.invoices.edit', $invoice))->assertOk()->assertInertia(fn ($p) => $p->where('navTab', 'sales'));

        $this->get(route('finance.invoices.show', $invoice))->assertOk()->assertInertia(fn ($p) => $p
            ->where('navTab', 'sales')->where('document.draft', true)->where('document.total', '2 500.00')
            ->where('document.accounts.0.identifier', 'CY17 0020 0128 0000 0012 0052 7600')
            ->where('can.issue', true)->where('can.send', false));

        $this->post(route('finance.invoices.issue', $invoice))->assertSessionHasNoErrors();
        $this->get(route('finance.invoices.show', $invoice))->assertInertia(fn ($p) => $p
            ->where('invoice.number', 'HOLD-2026-0001')->where('document.seller.name', 'Hold Ltd')->where('can.edit', false)->where('can.send', true));
        $this->get(route('finance.invoices.edit', $invoice))->assertNotFound();

        $pdf = $this->get(route('finance.invoices.pdf', $invoice))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        $this->post(route('finance.invoices.send', $invoice), ['email' => 'ap@acme.test'])->assertSessionHasNoErrors();
        Notification::assertSentOnDemand(InvoiceSent::class, fn (InvoiceSent $n, array $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'ap@acme.test' && $n->invoice->is($invoice));
        $this->assertNotNull($invoice->fresh()->sent_at);

        $this->get(route('finance.invoices.index'))->assertOk()->assertInertia(fn ($p) => $p
            ->where('invoices.data.0.number', 'HOLD-2026-0001')->where('summary.0.open', '2500'));
        $this->get(route('finance.bills.index'))->assertOk()->assertInertia(fn ($p) => $p->where('kind', 'purchase')->where('invoices.data', []));
    }

    public function test_a_payment_can_come_from_a_bank_statement_line(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $bank = $this->moneyAccount($this->hold);
        $this->post(route('finance.invoices.store'), $this->payload(['issue' => true]))->assertSessionHasNoErrors();
        $invoice = Invoice::query()->sole();
        $import = BankImport::query()->forceCreate(['money_account_id' => $bank->id, 'file_name' => 'march.csv', 'mapping' => '[]', 'rows_count' => 1, 'created_by' => $owner->id]);
        $row = BankImportRow::query()->forceCreate(['bank_import_id' => $import->id, 'money_account_id' => $bank->id, 'date' => '2026-03-20', 'amount' => '2500', 'description' => 'ACME INC HOLD-2026-0001']);

        $this->get(route('finance.invoices.show', $invoice))->assertInertia(fn ($p) => $p->where('payment.bankLines.0.id', $row->id));
        $this->post(route('finance.invoices.pay', $invoice), ['money_account_id' => $bank->id, 'date' => '2026-03-20', 'received' => '2500', 'bank_import_row_id' => $row->id])->assertSessionHasNoErrors();

        $this->assertSame('paid', $invoice->fresh()->status->value);
        $this->assertSame('booked', $row->fresh()->status);
        $this->assertSame($invoice->payments()->sole()->journal_entry_id, $row->fresh()->journal_entry_id);
    }

    public function test_readers_see_invoices_but_cannot_write_them(): void
    {
        $this->actingAs($this->owner());
        $this->post(route('finance.invoices.store'), $this->payload())->assertSessionHasNoErrors();
        $invoice = Invoice::query()->sole();

        $auditor = $this->userWithRole(SystemRole::Auditor);
        $this->actingAs($auditor)->get(route('finance.invoices.show', $invoice))->assertOk()->assertInertia(fn ($p) => $p->where('can.issue', false)->where('payment', null));
        $this->actingAs($auditor)->post(route('finance.invoices.issue', $invoice))->assertForbidden();
        $this->actingAs($auditor)->post(route('finance.invoices.store'), $this->payload())->assertForbidden();

        $employee = $this->userWithRole(SystemRole::Employee);
        $this->actingAs($employee)->get(route('finance.invoices.index'))->assertForbidden();
        $this->actingAs($employee)->get(route('finance.invoices.pdf', $invoice))->assertForbidden();
    }

    public function test_form_errors_point_at_the_line(): void
    {
        $this->actingAs($this->owner());
        $payload = $this->payload();
        $payload['lines'][] = ['description' => '', 'quantity' => '1', 'unit_price' => '10', 'gl_account_id' => $this->account($this->hold, '4200')->id];
        $this->post(route('finance.invoices.store'), $payload)->assertSessionHasErrors('lines.1.description');

        $payload = $this->payload();
        $payload['lines'][0]['gl_account_id'] = $this->account($this->hold, '6400')->id;
        $this->post(route('finance.invoices.store'), $payload)->assertSessionHasErrors('lines.0.gl_account_id');
        $this->assertSame(0, Invoice::query()->count());
    }
}
