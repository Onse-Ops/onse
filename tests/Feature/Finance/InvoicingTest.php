<?php

namespace Tests\Feature\Finance;

use App\Enums\InvoiceStatus;
use App\Enums\SystemRole;
use App\Invoicing\Invoices;
use App\Invoicing\TaxPresets;
use App\Ledger\EntryChanges;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\TaxRate;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/** Invoices, bills, credit notes and payments in the books (docs/invoicing.md). */
class InvoicingTest extends LedgerTestCase
{
    private Entity $hold;

    private Counterparty $customer;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hold = $this->entity();
        $this->hold->update(['country' => 'DE', 'legal_name' => 'Hold GmbH', 'vat_id' => 'DE123456789']);
        TaxPresets::install($this->hold);
        $this->customer = Counterparty::query()->create(['name' => 'Acme BV', 'kind' => 'customer', 'country' => 'NL', 'tax_id' => 'NL001', 'address' => 'Damrak 1, Amsterdam']);
        $this->user = $this->owner();
    }

    private function service(): Invoices
    {
        return app(Invoices::class);
    }

    private function tax(Entity $entity, string $kind): TaxRate
    {
        return TaxRate::query()->where('entity_id', $entity->id)->where('kind', $kind)->firstOrFail();
    }

    /** @param list<array<string, mixed>> $lines */
    private function draft(array $lines, array $over = [], ?Entity $entity = null): Invoice
    {
        $entity ??= $this->hold;

        return $this->service()->saveDraft([
            'entity_id' => $entity->id, 'kind' => 'sales', 'counterparty_id' => $this->customer->id,
            'currency_code' => 'EUR', 'issue_date' => '2026-03-10', 'due_date' => '2026-03-24', 'lines' => $lines, ...$over,
        ], $this->user);
    }

    private function line(string $price, ?TaxRate $tax = null, string $code = '4200', string $qty = '1', ?Entity $entity = null): array
    {
        return ['description' => 'Consulting', 'quantity' => $qty, 'unit_price' => $price, 'gl_account_id' => $this->account($entity ?? $this->hold, $code)->id, 'tax_rate_id' => $tax?->id];
    }

    /** Debit minus credit on an account (functional). */
    private function balance(Entity $entity, string $code): string
    {
        $id = $this->account($entity, $code)->id;
        $posted = JournalLine::query()->where('gl_account_id', $id)->whereHas('entry', fn ($q) => $q->where('status', 'posted'))->get();

        return Money::str($posted->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit)->minus($l->credit), BigDecimal::zero()));
    }

    public function test_a_sales_invoice_with_vat_is_numbered_and_booked(): void
    {
        $standard = $this->tax($this->hold, 'standard');
        $this->assertSame('VAT 19%', $standard->name);

        // A deleted draft does not use a number.
        $this->service()->deleteDraft($this->draft([$this->line('10', $standard)]), $this->user);

        $invoice = $this->draft([$this->line('500', $standard, qty: '2'), $this->line('-50', $standard)]);
        $this->assertSame('950', Money::str(Money::of($invoice->subtotal)));
        $this->assertSame('180.5', Money::str(Money::of($invoice->tax_total)));
        $this->assertSame('1130.5', Money::str(Money::of($invoice->total)));

        $invoice = $this->service()->issue($invoice, $this->user);
        $this->assertSame('HOLD-2026-0001', $invoice->number);
        $this->assertSame(InvoiceStatus::Issued, $invoice->status);
        $this->assertSame('Hold GmbH', $invoice->parties['seller']['name']);
        $this->assertSame('Damrak 1, Amsterdam', $invoice->parties['buyer']['address']);
        $this->assertSame('1130.5', $this->balance($this->hold, '1300'));
        $this->assertSame('-950', $this->balance($this->hold, '4200'));
        $this->assertSame('-180.5', $this->balance($this->hold, '2310'));
        $this->assertSame('posted', JournalEntry::query()->findOrFail($invoice->journal_entry_id)->status->value);

        // The next one gets the next number; issued documents are frozen.
        $this->assertSame('HOLD-2026-0002', $this->service()->issue($this->draft([$this->line('10')]), $this->user)->number);
        $this->expectException(LedgerException::class);
        $this->service()->saveDraft(['lines' => []], $this->user, $invoice);
    }

    public function test_a_reverse_charge_sale_has_no_vat_and_a_bill_self_assesses_it(): void
    {
        $rc = $this->tax($this->hold, 'reverse_charge');
        $sale = $this->service()->issue($this->draft([$this->line('1000', $rc)]), $this->user);
        $this->assertSame('0', Money::str(Money::of($sale->tax_total)));
        $this->assertSame('1000', $this->balance($this->hold, '1300'));

        $supplier = Counterparty::query()->create(['name' => 'Cloud SAS', 'kind' => 'vendor', 'country' => 'FR']);
        $bill = $this->service()->saveDraft([
            'entity_id' => $this->hold->id, 'kind' => 'purchase', 'counterparty_id' => $supplier->id, 'reference' => 'F-2026-77',
            'currency_code' => 'EUR', 'issue_date' => '2026-03-12', 'lines' => [$this->line('1000', $rc, '6400')],
        ], $this->user);
        $bill = $this->service()->issue($bill, $this->user);

        $this->assertSame('BILL-2026-0001', $bill->number);
        $this->assertSame('Cloud SAS', $bill->parties['seller']['name']);
        $this->assertSame('-1000', $this->balance($this->hold, '2100'));
        $this->assertSame('1000', $this->balance($this->hold, '6400'));
        // 19% both ways: recoverable and payable.
        $this->assertSame('190', $this->balance($this->hold, '1450'));
        $this->assertSame('-190', $this->balance($this->hold, '2310'));
    }

    public function test_payments_in_another_currency_clear_at_the_invoice_rate_with_fx(): void
    {
        $this->rate('USD', '0.9', '2026-03-10');
        $this->rate('USD', '0.95', '2026-04-01');
        $bank = $this->moneyAccount($this->hold);
        $usd = $this->moneyAccount($this->hold, 'USD', name: 'USD bank');
        $invoice = $this->service()->issue($this->draft([$this->line('1000')], ['currency_code' => 'USD']), $this->user);
        $this->assertSame('900', $this->balance($this->hold, '1300'));

        // 400 USD settled by 370 EUR: 360 cleared, 10 gain.
        $this->service()->recordPayment($invoice, ['money_account_id' => $bank->id, 'date' => '2026-04-01', 'received' => '370', 'amount' => '400'], $this->user);
        $this->assertSame('540', $this->balance($this->hold, '1300'));
        $this->assertSame('-10', $this->balance($this->hold, '7100'));
        $this->assertSame(InvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertSame('600', $invoice->fresh()->due());

        // Overpaying is refused; the rest in USD at 0.95 clears the last 540.
        try {
            $this->service()->recordPayment($invoice, ['money_account_id' => $usd->id, 'date' => '2026-04-01', 'received' => '601'], $this->user);
            $this->fail('overpayment accepted');
        } catch (LedgerException $e) {
            $this->assertSame('amount', $e->field);
        }
        $this->service()->recordPayment($invoice, ['money_account_id' => $usd->id, 'date' => '2026-04-01', 'received' => '600'], $this->user);
        $this->assertSame('0', $this->balance($this->hold, '1300'));
        $this->assertSame('-40', $this->balance($this->hold, '7100'));
        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
    }

    public function test_cancelling_issues_a_credit_note_and_clears_the_receivable(): void
    {
        $invoice = $this->service()->issue($this->draft([$this->line('300', $this->tax($this->hold, 'standard'))]), $this->user);
        $credit = $this->service()->cancel($invoice, $this->user, null, 'Wrong customer');

        $this->assertNotNull($credit);
        $this->assertSame('HOLD-CN-'.now()->year.'-0001', $credit->number);
        $this->assertSame($invoice->number, $credit->reference);
        $this->assertSame(InvoiceStatus::Cancelled, $invoice->fresh()->status);
        $this->assertSame('0', $this->balance($this->hold, '1300'));
        $this->assertSame('0', $this->balance($this->hold, '2310'));
        $this->assertSame('0', $credit->due());

        // A paid invoice cannot be cancelled this way.
        $paid = $this->service()->issue($this->draft([$this->line('50')]), $this->user);
        $this->service()->recordPayment($paid, ['money_account_id' => $this->moneyAccount($this->hold)->id, 'date' => '2026-03-11', 'received' => '20'], $this->user);
        $this->expectException(LedgerException::class);
        $this->service()->cancel($paid, $this->user);
    }

    public function test_an_invoice_to_our_own_company_books_both_sides(): void
    {
        $opco = $this->entity('OPCO');
        $holdBank = $this->moneyAccount($this->hold);
        $opcoBank = $this->moneyAccount($opco);

        // Only intercompany revenue for group-internal sales.
        try {
            $this->draft([$this->line('500')], ['counterparty_id' => null, 'partner_entity_id' => $opco->id]);
            $this->fail('ordinary revenue accepted');
        } catch (LedgerException $e) {
            $this->assertSame('lines.0.gl_account_id', $e->field);
        }

        $invoice = $this->service()->issue($this->draft([$this->line('500', code: '4800')], ['counterparty_id' => null, 'partner_entity_id' => $opco->id]), $this->user);
        $bill = $invoice->mirror()->firstOrFail();
        $this->assertSame('BILL-2026-0001', $bill->number);
        $this->assertSame($invoice->number, $bill->reference);
        $this->assertSame($opco->id, $bill->entity_id);
        $this->assertSame('-500', $this->balance($this->hold, '4800'));
        $this->assertSame('500', $this->balance($opco, '6850'));
        $entries = JournalEntry::query()->whereIn('id', [$invoice->journal_entry_id, $bill->journal_entry_id])->get();
        $this->assertCount(1, $entries->pluck('group_uuid')->unique()->filter());

        // The buyer's bill is paid through the seller's invoice: one step, both sides.
        try {
            $this->service()->recordPayment($bill, ['money_account_id' => $opcoBank->id, 'date' => '2026-03-20', 'received' => '500'], $this->user);
            $this->fail('paid from the bill');
        } catch (LedgerException) {
        }
        $this->service()->recordPayment($invoice, ['money_account_id' => $holdBank->id, 'partner_money_account_id' => $opcoBank->id, 'date' => '2026-03-20', 'received' => '500'], $this->user);

        $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
        $this->assertSame(InvoiceStatus::Paid, $bill->fresh()->status);
        $this->assertSame('500', (string) BigDecimal::of($this->balance($this->hold, $holdBank->glAccount->code)));
        $this->assertSame('-500', (string) BigDecimal::of($this->balance($opco, $opcoBank->glAccount->code)));
        $ic = fn (Entity $e) => JournalLine::query()->whereHas('account', fn ($q) => $q->where('entity_id', $e->id)->whereNotNull('counterpart_entity_id'))->get()
            ->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus($l->debit)->minus($l->credit), BigDecimal::zero());
        $this->assertTrue($ic($this->hold)->isZero());
        $this->assertTrue($ic($opco)->isZero());
    }

    public function test_a_bill_above_the_approval_limit_needs_a_second_person(): void
    {
        $this->hold->update(['expense_approval_threshold' => '100']);
        $clerk = $this->userWithRole(SystemRole::Finance);
        $supplier = Counterparty::query()->create(['name' => 'Agency', 'kind' => 'vendor']);
        $bill = $this->service()->saveDraft([
            'entity_id' => $this->hold->id, 'kind' => 'purchase', 'counterparty_id' => $supplier->id,
            'currency_code' => 'EUR', 'issue_date' => '2026-03-12', 'lines' => [$this->line('500', null, '6300')],
        ], $clerk);

        try {
            $this->service()->issue($bill, $clerk);
            $this->fail('the clerk recorded their own large bill');
        } catch (LedgerException) {
            $this->assertTrue($bill->fresh()->isDraft());
        }
        $this->assertSame('BILL-2026-0001', $this->service()->issue($bill, $this->user)->number);
    }

    public function test_invoice_entries_are_changed_only_from_the_invoice(): void
    {
        $invoice = $this->service()->issue($this->draft([$this->line('100')]), $this->user);

        $this->expectException(ValidationException::class);
        app(EntryChanges::class)->reverse(JournalEntry::query()->findOrFail($invoice->journal_entry_id), null, $this->user);
    }
}
