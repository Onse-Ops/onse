# Invoicing

Sales invoices, purchase bills, credit notes and payments, booked straight
into the ledger. Built for EU, US and offshore companies of one holding group.

## What a document is

| Kind          | Who issues it                          | Number                                                       | Booked on issue                                                  |
| ------------- | -------------------------------------- | ------------------------------------------------------------ | ---------------------------------------------------------------- |
| Sales invoice | us                                     | ours: `{prefix}{YYYY}-{0001}`, no gaps, per company per year | Dr receivable (1300) · Cr revenue · Cr VAT payable (2310)        |
| Credit note   | us, cancelling an unpaid sales invoice | ours: `{prefix}CN-{YYYY}-{0001}`                             | the mirror of the invoice                                        |
| Purchase bill | a supplier                             | ours `BILL-{YYYY}-{0001}` + their number as reference        | Dr expense/asset · Dr VAT recoverable (1450) · Cr payable (2100) |

- Draft → issued → paid; partly paid and overdue are shown, not stored.
  Cancelled: credit note (sales) or reversal (bills). An issued document is
  never edited; the seller and buyer details are frozen at issue.
- A number is taken only when the document is issued (counter row locked), so
  drafts never burn numbers.
- Entries carry `meta.source = invoice`; the transaction screens refuse to
  change them (like payroll). Bills above the company's approval limit are
  recorded by a second person with finance.approve (four-eyes).

## Tax

Per company tax rates (`tax_rates`), each with a kind:

- `standard` / `reduced`: tax = net × rate.
- `zero`, `exempt`, `out_of_scope`: no tax, a note on the invoice
  (e.g. "Export of services — outside the scope of VAT").
- `reverse_charge`: no tax on our sales invoice, with the EU note
  (Art. 196 Directive 2006/112/EC); on a purchase bill we self-assess:
  Dr VAT recoverable / Cr VAT payable at the rate.

Presets by country (`config/tax_presets.php`): the 27 EU states (standard +
reverse charge + export), UK, Switzerland, Norway, UAE, Singapore, Australia,
Canada; the US starts with "No sales tax" (state sales tax is added by hand);
offshore jurisdictions (BVI, Cayman, Seychelles, Bahamas, Bermuda, Panama,
Belize, Marshall Islands, Hong Kong…) get "No tax". Rates are defaults to
check with the accountant, editable per company.

The form suggests the rate from the seller and buyer: same EU country →
standard; another EU country with a VAT ID → reverse charge; outside the EU →
outside scope; elsewhere → the company's first standard rate, else no tax.

## Payments

- Recorded on the document: money account, date, amount received (account
  currency) and, when currencies differ, how much of the invoice it settles.
  Dr money / Cr receivable (sales) or Dr payable / Cr money (bills); the
  receivable is cleared at the invoice's own rate, the difference goes to FX
  (7100). Partial payments allowed, overpayment refused.
- A pending bank-inbox line can be chosen as the payment: the entry is created
  and the line matched in one step.

## Between our own companies

A sales invoice to another company of the group posts both sides together
(one `group_uuid`): the seller's intercompany receivable and revenue (4800),
the buyer's purchase bill with intercompany expense (6850) and payable. Paying
it moves money and clears both sides at once. Cancelling cancels both.

## Documents

PDF (English, like the books): seller and buyer blocks with legal name,
address, registration, tax and VAT IDs; lines; tax by rate; totals; paid and
due; tax notes; payment instructions (chosen bank accounts with IBAN, wallets
with network, token and address); company footer. Sent by email to the
customer with the PDF attached.

## Later

Recurring invoices, payment reminders, partial credit notes, wallet-inbox
matching, aging in the Forecast, MCP tools, AI reading supplier bills,
e-invoicing (Peppol / national formats), multi-rate US sales tax by state.
