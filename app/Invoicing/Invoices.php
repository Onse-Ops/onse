<?php

namespace App\Invoicing;

use App\Banking\BankInbox;
use App\Commitments\PaymentMatcher;
use App\Enums\AccountType;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Enums\TaxKind;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Models\BankImportRow;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Wallet;
use App\Modules\Module;
use App\Modules\Modules;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of invoices, bills, credit notes and their payments
 * (docs/invoicing.md). Callers check the Gate abilities; this class keeps the
 * documents and the books consistent.
 */
final class Invoices
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly OperationSupport $support,
        private readonly Numbering $numbering,
    ) {}

    /**
     * Create or replace a draft.
     *
     * @param  array<string, mixed>  $input  entity_id, kind, counterparty_id | partner_entity_id, currency_code, issue_date,
     *                                       due_date?, supply_date?, reference?, notes?, rate?, payment_options?,
     *                                       lines: list<{description, quantity, unit_price, gl_account_id, tax_rate_id?}>
     */
    public function saveDraft(array $input, User $user, ?Invoice $invoice = null): Invoice
    {
        return DB::transaction(function () use ($input, $user, $invoice) {
            if ($invoice !== null) {
                $invoice = $this->lock($invoice);
                if (! $invoice->isDraft()) {
                    throw new LedgerException(__('Only drafts can be changed. Cancel the document and issue a new one.'));
                }
            }

            $entity = $invoice !== null ? $invoice->entity : Entity::query()->find((int) ($input['entity_id'] ?? 0));
            if ($entity === null) {
                throw new LedgerException(__('Choose an entity.'), 'entity_id');
            }
            $kind = $invoice !== null ? $invoice->kind : InvoiceKind::tryFrom((string) ($input['kind'] ?? ''));
            if ($kind === null) {
                throw new LedgerException(__('Choose sales invoice or purchase bill.'), 'kind');
            }

            [$counterpartyId, $partnerId] = $this->partner($input, $entity, $kind);
            $currency = (string) ($input['currency_code'] ?? '');
            if (! Currency::query()->where('code', $currency)->where('is_active', true)->exists()) {
                throw new LedgerException(__('Choose a currency.'), 'currency_code');
            }
            $issueDate = $this->date($input['issue_date'] ?? null, 'issue_date') ?? throw new LedgerException(__('Enter the issue date.'), 'issue_date');
            $dueDate = $this->date($input['due_date'] ?? null, 'due_date');
            if ($dueDate !== null && $dueDate->lt($issueDate)) {
                throw new LedgerException(__('The due date cannot be before the issue date.'), 'due_date');
            }
            $rate = filled($input['rate'] ?? null) ? (string) $this->support->rate($currency, $entity, $issueDate, $input['rate']) : null;

            $lines = $this->lines((array) ($input['lines'] ?? []), $entity, $kind, $partnerId !== null, $currency);
            $subtotal = array_reduce($lines, fn (BigDecimal $c, array $l) => $c->plus($l['net']), BigDecimal::zero());
            $tax = array_reduce($lines, fn (BigDecimal $c, array $l) => $c->plus($l['tax']), BigDecimal::zero());
            $total = $subtotal->plus($tax);
            if (! $total->isPositive()) {
                throw new LedgerException(__('The total must be greater than zero.'), 'lines');
            }

            $attributes = [
                'counterparty_id' => $counterpartyId,
                'partner_entity_id' => $partnerId,
                'currency_code' => $currency,
                'issue_date' => $issueDate->toDateString(),
                'due_date' => $dueDate?->toDateString(),
                'supply_date' => $this->date($input['supply_date'] ?? null, 'supply_date')?->toDateString(),
                'reference' => filled($input['reference'] ?? null) ? trim((string) $input['reference']) : null,
                'notes' => filled($input['notes'] ?? null) ? trim((string) $input['notes']) : null,
                'rate' => $rate,
                'payment_options' => $kind === InvoiceKind::Sales ? $this->paymentOptions((array) ($input['payment_options'] ?? []), $entity) : null,
            ];

            if ($invoice === null) {
                $invoice = new Invoice(['entity_id' => $entity->id, 'kind' => $kind, ...$attributes]);
                $invoice->created_by = $user->id;
            } else {
                $invoice->fill($attributes);
            }
            $invoice->updated_by = $user->id;
            $invoice->forceFill(['subtotal' => (string) $subtotal, 'tax_total' => (string) $tax, 'total' => (string) $total])->save();

            $invoice->lines()->delete();
            foreach ($lines as $i => $l) {
                $invoice->lines()->create([
                    'position' => $i + 1,
                    'description' => $l['description'],
                    'quantity' => (string) $l['quantity'],
                    'unit_price' => (string) $l['unit_price'],
                    'gl_account_id' => $l['account']->id,
                    'tax_rate_id' => $l['taxRate']?->id,
                    'tax_name' => $l['taxRate']?->name,
                    'tax_kind' => $l['taxRate']?->kind,
                    'tax_rate' => $l['taxRate'] !== null ? (string) $l['taxRate']->rate : '0',
                    'net' => (string) $l['net'],
                    'tax' => (string) $l['tax'],
                ]);
            }

            return $invoice->refresh();
        });
    }

    public function deleteDraft(Invoice $invoice, User $user): void
    {
        DB::transaction(function () use ($invoice, $user) {
            $invoice = $this->lock($invoice);
            if (! $invoice->isDraft()) {
                throw new LedgerException(__('Only drafts can be deleted. Cancel an issued document instead.'));
            }
            activity('finance')->causedBy($user)->performedOn($invoice)->event('invoice_deleted')->log('invoice_deleted');
            $invoice->lines()->delete();
            $invoice->delete();
        });
    }

    /**
     * Give the draft its number, freeze both parties' details and book it.
     * An intercompany invoice also books the buyer's bill, posted together.
     */
    public function issue(Invoice $invoice, User $user): Invoice
    {
        return DB::transaction(function () use ($invoice, $user) {
            $invoice = $this->lock($invoice);
            if (! $invoice->isDraft()) {
                throw new LedgerException(__('This document is already issued.'));
            }
            $invoice->load(['entity', 'counterparty', 'partnerEntity', 'lines.account']);
            $entity = $invoice->entity;
            $date = $invoice->issue_date;
            $rate = $invoice->rate !== null ? BigDecimal::of($invoice->rate) : $this->support->rate($invoice->currency_code, $entity, $date);

            if ($invoice->kind === InvoiceKind::Purchase) {
                $this->assertBillApproval($invoice, $rate, $user);
            }

            $series = $invoice->kind === InvoiceKind::Sales ? Numbering::SALES : Numbering::PURCHASE;
            $invoice->number = $this->numbering->next($entity, $series, $date->year);
            $invoice->parties = $this->parties($invoice);
            // Nobody sees the wallets, or what arrives in them, while they are off.
            if (! Modules::on(Module::Crypto) && ($invoice->payment_options['wallets'] ?? []) !== []) {
                $invoice->payment_options = [...$invoice->payment_options, 'wallets' => []];
            }

            $uuid = $invoice->partner_entity_id !== null ? (string) Str::uuid() : null;
            $entry = $this->ledger->createDraft(
                $entity, $date, $this->entryDescription($invoice),
                $invoice->kind === InvoiceKind::Sales ? JournalType::Invoice : JournalType::Bill,
                $this->issueLines($invoice, $entity, $rate), $user,
                ['source' => 'invoice', 'invoice_id' => $invoice->id], $uuid,
            );
            $entries = [$entry];

            $mirror = null;
            if ($invoice->partner_entity_id !== null) {
                $mirror = $this->mirrorBill($invoice, $user);
                $buyer = $invoice->partnerEntity;
                $mirrorRate = $this->support->rate($invoice->currency_code, $buyer, $date);
                $entries[] = $mirrorEntry = $this->ledger->createDraft(
                    $buyer, $date, $this->entryDescription($mirror), JournalType::Bill,
                    $this->issueLines($mirror->load(['lines.account', 'entity', 'partnerEntity']), $buyer, $mirrorRate), $user,
                    ['source' => 'invoice', 'invoice_id' => $mirror->id], $uuid,
                );
                $mirror->forceFill(['journal_entry_id' => $mirrorEntry->id])->save();
            }

            $this->ledger->postGroup($entries, $user);

            $invoice->forceFill([
                'status' => InvoiceStatus::Issued,
                'journal_entry_id' => $entry->id,
                'mirror_id' => $mirror?->id,
                'issued_by' => $user->id,
                'issued_at' => now(),
            ])->save();
            $mirror?->forceFill(['mirror_id' => $invoice->id])->save();

            activity('finance')->causedBy($user)->performedOn($invoice)->event('invoice_issued')
                ->withProperties(['number' => $invoice->number, 'total' => Money::str(Money::of($invoice->total)), 'currency' => $invoice->currency_code])
                ->log('invoice_issued');
            // It may be how an expected payment arrives.
            PaymentMatcher::invoiceChangedAfterCommit($invoice);

            return $invoice;
        });
    }

    /**
     * Record money received for a sales invoice, or paid for a bill.
     *
     * @param  array<string, mixed>  $input  money_account_id, date, received, amount? (of the invoice, when the
     *                                       account's currency differs), rate?, bank_import_row_id?,
     *                                       intercompany: partner_money_account_id, partner_paid?
     */
    public function recordPayment(Invoice $invoice, array $input, User $user): InvoicePayment
    {
        return DB::transaction(function () use ($invoice, $input, $user) {
            $invoice = $this->lock($invoice);
            if ($invoice->status !== InvoiceStatus::Issued || $invoice->isCreditNote()) {
                throw new LedgerException(__('Only issued, unpaid documents take payments.'));
            }
            if ($invoice->kind === InvoiceKind::Purchase && $invoice->partner_entity_id !== null) {
                throw new LedgerException(__('Pay an intercompany bill from the seller’s invoice: one payment settles both sides.'));
            }
            $entity = $invoice->entity;
            $date = $this->date($input['date'] ?? null, 'date') ?? throw new LedgerException(__('Enter the payment date.'), 'date');
            if ($date->lt($invoice->issue_date)) {
                throw new LedgerException(__('The payment cannot be dated before the invoice.'), 'date');
            }
            $account = $this->support->moneyAccount($input['money_account_id'] ?? null, $entity, 'money_account_id');
            $received = $this->support->positiveAmount($input['received'] ?? null, 'received', $account->currency_code);
            $amount = $account->currency_code === $invoice->currency_code && blank($input['amount'] ?? null)
                ? $received
                : $this->support->positiveAmount($input['amount'] ?? null, 'amount', $invoice->currency_code);
            if ($account->currency_code === $invoice->currency_code && ! $amount->isEqualTo($received)) {
                throw new LedgerException(__('The account is in :currency like the invoice, so the amounts must match.', ['currency' => $invoice->currency_code]), 'amount');
            }
            $open = Money::of($invoice->total)->minus(Money::of($invoice->paid_total));
            if ($amount->isGreaterThan($open)) {
                throw new LedgerException(__('Only :amount :currency is still due.', ['amount' => Money::str($open), 'currency' => $invoice->currency_code]), 'amount');
            }
            $final = $amount->isEqualTo($open);

            $sales = $invoice->kind === InvoiceKind::Sales;
            $settle = $this->settlementAccount($invoice, $entity);
            $cleared = $this->cleared($invoice, $settle, $amount, $final);
            $rate = $this->support->rate($account->currency_code, $entity, $date, $input['rate'] ?? null);
            $description = ($sales ? 'Payment received for ' : 'Payment of ').$invoice->number;
            $lines = $this->paymentLines($entity, $account, $settle, $invoice, $received, $rate, $amount, $cleared, $sales, $description);

            $uuid = $invoice->partner_entity_id !== null ? (string) Str::uuid() : null;
            $entry = $this->ledger->createDraft($entity, $date, $description, JournalType::InvoicePayment, $lines, $user, ['source' => 'invoice', 'invoice_id' => $invoice->id], $uuid);
            $entries = [$entry];

            // Intercompany: the buyer pays from its own account in the same step.
            $mirrorPayment = null;
            if ($invoice->partner_entity_id !== null) {
                $mirror = $this->lock(Invoice::query()->findOrFail((int) $invoice->mirror_id));
                $buyer = $mirror->entity;
                $from = $this->support->moneyAccount($input['partner_money_account_id'] ?? null, $buyer, 'partner_money_account_id');
                $paid = $from->currency_code === $account->currency_code && blank($input['partner_paid'] ?? null)
                    ? $received
                    : $this->support->positiveAmount($input['partner_paid'] ?? null, 'partner_paid', $from->currency_code);
                $buyerSettle = $this->settlementAccount($mirror, $buyer);
                $buyerCleared = $this->cleared($mirror, $buyerSettle, $amount, $final);
                $buyerRate = $this->support->rate($from->currency_code, $buyer, $date);
                $buyerDescription = 'Payment of '.$mirror->number.' ('.$invoice->number.')';
                $entries[] = $buyerEntry = $this->ledger->createDraft(
                    $buyer, $date, $buyerDescription, JournalType::InvoicePayment,
                    $this->paymentLines($buyer, $from, $buyerSettle, $mirror, $paid, $buyerRate, $amount, $buyerCleared, false, $buyerDescription),
                    $user, ['source' => 'invoice', 'invoice_id' => $mirror->id], $uuid,
                );
                $mirrorPayment = $mirror->payments()->create([
                    'money_account_id' => $from->id, 'date' => $date->toDateString(), 'amount' => (string) $amount,
                    'received' => (string) $paid, 'cleared' => (string) $buyerCleared, 'created_by' => $user->id, 'journal_entry_id' => $buyerEntry->id,
                ]);
                $this->settle($mirror, $amount, $final);
            }

            $this->ledger->postGroup($entries, $user);

            $payment = $invoice->payments()->create([
                'money_account_id' => $account->id, 'date' => $date->toDateString(), 'amount' => (string) $amount,
                'received' => (string) $received, 'cleared' => (string) $cleared, 'created_by' => $user->id, 'journal_entry_id' => $entry->id,
            ]);
            $this->settle($invoice, $amount, $final);

            // The statement line this payment came from is matched in the same step.
            if (filled($input['bank_import_row_id'] ?? null)) {
                $row = BankImportRow::query()->whereKey((int) $input['bank_import_row_id'])->first();
                if ($row === null || $row->money_account_id !== $account->id) {
                    throw new LedgerException(__('Choose a statement line of this account.'), 'bank_import_row_id');
                }
                try {
                    app(BankInbox::class)->link($row, $entry->id, $user);
                } catch (LedgerException $e) {
                    throw new LedgerException($e->getMessage(), 'bank_import_row_id');
                }
            }

            activity('finance')->causedBy($user)->performedOn($invoice)->event('invoice_paid')
                ->withProperties(['amount' => Money::str($amount), 'currency' => $invoice->currency_code, 'mirror_payment' => $mirrorPayment?->id])
                ->log('invoice_paid');
            PaymentMatcher::invoiceChangedAfterCommit($invoice);

            return $payment;
        });
    }

    /**
     * Cancel an unpaid document: a sales invoice gets a credit note (its own
     * number, the mirror booking); a bill is reversed. Intercompany: both sides.
     */
    public function cancel(Invoice $invoice, User $user, ?CarbonImmutable $date = null, ?string $reason = null): ?Invoice
    {
        return DB::transaction(function () use ($invoice, $user, $date, $reason) {
            $invoice = $this->lock($invoice);
            if ($invoice->status !== InvoiceStatus::Issued || $invoice->isCreditNote()) {
                throw new LedgerException(__('Only issued documents can be cancelled.'));
            }
            if (Money::of($invoice->paid_total)->isPositive()) {
                throw new LedgerException(__('This document has payments. Partial credit notes are not supported yet; reverse the payments first.'));
            }
            if ($invoice->kind === InvoiceKind::Purchase && $invoice->partner_entity_id !== null) {
                throw new LedgerException(__('Cancel an intercompany bill from the seller’s invoice.'));
            }
            $date ??= CarbonImmutable::today();
            if ($date->lt($invoice->issue_date)) {
                $date = $invoice->issue_date;
            }
            $entity = $invoice->entity;
            $uuid = $invoice->mirror_id !== null ? (string) Str::uuid() : null;

            $credit = null;
            $why = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
            if ($invoice->kind === InvoiceKind::Sales) {
                $credit = new Invoice([
                    'entity_id' => $entity->id, 'kind' => InvoiceKind::Sales, 'type' => 'credit_note',
                    'counterparty_id' => $invoice->counterparty_id, 'partner_entity_id' => $invoice->partner_entity_id,
                    'currency_code' => $invoice->currency_code, 'issue_date' => $date->toDateString(),
                    'reference' => $invoice->number, 'notes' => $why,
                ]);
                $credit->forceFill([
                    'status' => InvoiceStatus::Issued, 'credit_of_id' => $invoice->id,
                    'number' => $this->numbering->next($entity, Numbering::CREDIT_NOTE, $date->year),
                    'parties' => $invoice->parties, 'subtotal' => $invoice->subtotal, 'tax_total' => $invoice->tax_total, 'total' => $invoice->total,
                    'created_by' => $user->id, 'updated_by' => $user->id, 'issued_by' => $user->id, 'issued_at' => now(),
                ])->save();
                foreach ($invoice->lines as $line) {
                    $credit->lines()->create($line->only(['position', 'description', 'quantity', 'unit_price', 'gl_account_id', 'tax_rate_id', 'tax_name', 'tax_kind', 'tax_rate', 'net', 'tax']));
                }
            }

            /** @var JournalEntry $entry */
            $entry = JournalEntry::query()->findOrFail((int) $invoice->journal_entry_id);
            $reversal = $this->ledger->reverse($entry, $date, $user, ($credit !== null ? 'Credit note '.$credit->number : 'Bill cancelled').($why !== null ? ': '.$why : ''), $uuid);
            $credit?->forceFill(['journal_entry_id' => $reversal->id])->save();
            $invoice->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()])->save();

            if ($invoice->mirror_id !== null) {
                $mirror = $this->lock(Invoice::query()->findOrFail($invoice->mirror_id));
                $this->ledger->reverse(JournalEntry::query()->findOrFail((int) $mirror->journal_entry_id), $date, $user, 'Cancelled by '.($credit->number ?? $invoice->number), $uuid);
                $mirror->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()])->save();
            }

            activity('finance')->causedBy($user)->performedOn($invoice)->event('invoice_cancelled')
                ->withProperties(['credit_note' => $credit?->number, 'reason' => $why])->log('invoice_cancelled');

            return $credit;
        });
    }

    public function markSent(Invoice $invoice): void
    {
        $invoice->forceFill(['sent_at' => now()])->save();
    }

    // ---------------------------------------------------------------- drafts

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: int|null, 1: int|null} counterparty id, partner entity id
     */
    private function partner(array $input, Entity $entity, InvoiceKind $kind): array
    {
        $partnerId = filled($input['partner_entity_id'] ?? null) ? (int) $input['partner_entity_id'] : null;
        $counterpartyId = filled($input['counterparty_id'] ?? null) ? (int) $input['counterparty_id'] : null;

        if ($partnerId !== null) {
            if ($kind !== InvoiceKind::Sales) {
                throw new LedgerException(__('Bills between our companies are created by the seller’s invoice.'), 'partner_entity_id');
            }
            if ($partnerId === $entity->id) {
                throw new LedgerException(__('A company cannot invoice itself.'), 'partner_entity_id');
            }
            if (! Entity::query()->whereKey($partnerId)->exists()) {
                throw new LedgerException(__('Choose a company of the group.'), 'partner_entity_id');
            }

            return [null, $partnerId];
        }
        if ($counterpartyId === null || ! Counterparty::query()->whereKey($counterpartyId)->whereNull('archived_at')->exists()) {
            throw new LedgerException($kind === InvoiceKind::Sales ? __('Choose the customer.') : __('Choose the supplier.'), 'counterparty_id');
        }

        return [$counterpartyId, null];
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{description: string, quantity: BigDecimal, unit_price: BigDecimal, account: GlAccount, taxRate: TaxRate|null, net: BigDecimal, tax: BigDecimal}>
     */
    private function lines(array $rows, Entity $entity, InvoiceKind $kind, bool $intercompany, string $currency): array
    {
        $rows = array_values(array_filter($rows, fn ($r) => is_array($r) && (filled($r['description'] ?? null) || filled($r['unit_price'] ?? null))));
        if ($rows === []) {
            throw new LedgerException(__('Add at least one line.'), 'lines');
        }
        if (count($rows) > 200) {
            throw new LedgerException(__('At most :n lines.', ['n' => 200]), 'lines');
        }

        $out = [];
        foreach ($rows as $i => $r) {
            $field = "lines.{$i}";
            $description = trim((string) ($r['description'] ?? ''));
            if ($description === '') {
                throw new LedgerException(__('Describe the line.'), "{$field}.description");
            }
            $quantity = $this->support->decimal(filled($r['quantity'] ?? null) ? $r['quantity'] : '1', "{$field}.quantity");
            if (! $quantity->isPositive()) {
                throw new LedgerException(__('The quantity must be greater than zero.'), "{$field}.quantity");
            }
            $price = $this->support->decimal($r['unit_price'] ?? null, "{$field}.unit_price");
            $net = Money::round($quantity->multipliedBy($price), $currency);
            if ($net->isZero()) {
                throw new LedgerException(__('The line amount cannot be zero.'), "{$field}.unit_price");
            }

            $account = $this->lineAccount($r['gl_account_id'] ?? null, $entity, $kind, $intercompany, "{$field}.gl_account_id");
            $taxRate = null;
            if (filled($r['tax_rate_id'] ?? null)) {
                $taxRate = TaxRate::query()->whereKey((int) $r['tax_rate_id'])->where('entity_id', $entity->id)->where('is_active', true)->first()
                    ?? throw new LedgerException(__('Choose a tax rate of :entity.', ['entity' => $entity->code]), "{$field}.tax_rate_id");
            }
            $tax = $taxRate !== null && $taxRate->kind->charges()
                ? Money::round($net->multipliedBy((string) $taxRate->rate)->dividedBy(100, Money::SCALE, RoundingMode::HalfUp), $currency)
                : BigDecimal::zero();

            $out[] = ['description' => $description, 'quantity' => $quantity, 'unit_price' => $price, 'account' => $account, 'taxRate' => $taxRate, 'net' => $net, 'tax' => $tax];
        }

        return $out;
    }

    private function lineAccount(mixed $id, Entity $entity, InvoiceKind $kind, bool $intercompany, string $field): GlAccount
    {
        $account = GlAccount::query()->categories($kind === InvoiceKind::Sales ? AccountType::Revenue : AccountType::Expense)
            ->where('entity_id', $entity->id)->whereKey((int) $id)->first();
        $allowed = $kind === InvoiceKind::Sales ? [AccountType::Revenue] : [AccountType::Expense, AccountType::Asset];

        if ($account === null || ! in_array($account->type, $allowed, true)) {
            throw new LedgerException($kind === InvoiceKind::Sales ? __('Choose an income account.') : __('Choose an expense or asset account.'), $field);
        }
        // Group-internal sales are eliminated in consolidation: intercompany revenue only.
        if ($intercompany && ! $account->is_intercompany) {
            throw new LedgerException(__('Invoices to our own companies go to intercompany revenue.'), $field);
        }

        return $account;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{accounts: list<int>, wallets: list<int>}
     */
    private function paymentOptions(array $options, Entity $entity): array
    {
        $accounts = array_map('intval', (array) ($options['accounts'] ?? []));
        $wallets = array_map('intval', (array) ($options['wallets'] ?? []));

        return [
            'accounts' => array_values(MoneyAccount::query()->active()->where('entity_id', $entity->id)->whereIn('id', $accounts)->pluck('id')->map(fn ($id) => (int) $id)->all()),
            'wallets' => array_values(Wallet::query()->where('is_active', true)->where('entity_id', $entity->id)->whereIn('id', $wallets)->pluck('id')->map(fn ($id) => (int) $id)->all()),
        ];
    }

    private function date(mixed $value, string $field): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new LedgerException(__('Enter a date like 2026-12-31.'), $field);
        }

        return CarbonImmutable::parse($value)->startOfDay();
    }

    private function lock(Invoice $invoice): Invoice
    {
        return Invoice::query()->with(['entity', 'lines'])->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

    // --------------------------------------------------------------- booking

    /**
     * Sales: Dr receivable · Cr income · Cr VAT payable.
     * Bill:  Dr expense · Dr VAT recoverable · Cr payable; a reverse charge is
     *        self-assessed (Dr VAT recoverable · Cr VAT payable).
     * The receivable/payable takes the exact functional sum of the other
     * lines, so per-line rounding never unbalances the entry.
     *
     * @return list<LineInput>
     */
    private function issueLines(Invoice $invoice, Entity $entity, BigDecimal $rate): array
    {
        $sales = $invoice->kind === InvoiceKind::Sales;
        $currency = $invoice->currency_code;
        $counterparty = $invoice->counterparty_id;
        $label = $invoice->number;
        $lines = [];
        $functional = BigDecimal::zero(); // net of the lines below, on the income/expense side

        $add = function (GlAccount $account, BigDecimal $amount, bool $incomeSide, string $description) use (&$lines, &$functional, $sales, $currency, $rate, $counterparty, $entity) {
            if ($amount->isZero()) {
                return;
            }
            // Income side of a sale is a credit; of a bill, a debit. A negative amount flips it.
            $debit = $sales ? ! $incomeSide : $incomeSide;
            if ($amount->isNegative()) {
                $debit = ! $debit;
            }
            $f = $this->support->functional($amount->abs(), $rate, $entity);
            $functional = $amount->isNegative() ? $functional->minus($f) : $functional->plus($f);
            $lines[] = new LineInput($account, $debit, $currency, $amount->abs(), $rate, $counterparty, $description, $f);
        };

        foreach ($invoice->lines as $line) {
            $add($line->account, Money::of($line->net), true, $label.' — '.Str::limit($line->description, 200));
        }

        $tax = Money::of($invoice->tax_total);
        if (! $tax->isZero()) {
            $add(ChartOfAccounts::system($entity, $sales ? 'vat_payable' : 'vat_recoverable'), $tax, true, $label.' — tax');
        }

        // Reverse charge on a bill: the buyer accounts for the tax both ways.
        if (! $sales) {
            $selfAssessed = BigDecimal::zero();
            foreach ($invoice->lines as $line) {
                if ($line->tax_kind === TaxKind::ReverseCharge) {
                    $selfAssessed = $selfAssessed->plus(Money::round(Money::of($line->net)->multipliedBy((string) $line->tax_rate)->dividedBy(100, Money::SCALE, RoundingMode::HalfUp), $currency));
                }
            }
            if ($selfAssessed->isPositive()) {
                $f = $this->support->functional($selfAssessed, $rate, $entity);
                $lines[] = new LineInput(ChartOfAccounts::system($entity, 'vat_recoverable'), true, $currency, $selfAssessed, $rate, null, $label.' — reverse charge', $f);
                $lines[] = new LineInput(ChartOfAccounts::system($entity, 'vat_payable'), false, $currency, $selfAssessed, $rate, null, $label.' — reverse charge', $f);
            }
        }

        $settle = $this->settlementAccount($invoice, $entity);
        $lines[] = new LineInput($settle, $sales, $currency, Money::of($invoice->total), $rate, $counterparty, $label.' — '.$invoice->partnerName(), $functional);

        return $lines;
    }

    /** The receivable or payable the document sits on until paid. */
    private function settlementAccount(Invoice $invoice, Entity $entity): GlAccount
    {
        $sales = $invoice->kind === InvoiceKind::Sales;
        if ($invoice->partner_entity_id !== null) {
            return ChartOfAccounts::intercompany($entity, Entity::query()->findOrFail($invoice->partner_entity_id), $sales);
        }

        return ChartOfAccounts::system($entity, $sales ? 'accounts_receivable' : 'accounts_payable');
    }

    /**
     * How much of the receivable/payable (functional) a payment clears: its
     * share at the document's own rate; the last payment clears the rest.
     */
    private function cleared(Invoice $invoice, GlAccount $settle, BigDecimal $amount, bool $final): BigDecimal
    {
        $booked = JournalLine::query()->where('journal_entry_id', $invoice->journal_entry_id)->where('gl_account_id', $settle->id)->get()
            ->reduce(fn (BigDecimal $c, JournalLine $l) => $c->plus(BigDecimal::of($l->debit))->plus(BigDecimal::of($l->credit)), BigDecimal::zero());
        $before = $invoice->payments()->get()->reduce(fn (BigDecimal $c, InvoicePayment $p) => $c->plus(BigDecimal::of($p->cleared)), BigDecimal::zero());

        if ($final) {
            return $booked->minus($before);
        }

        $currency = $invoice->entity->functional_currency;

        return Money::round($booked->multipliedBy($amount)->dividedBy(Money::of($invoice->total), Money::SCALE, RoundingMode::HalfUp), $currency);
    }

    /**
     * Sales: Dr money · Cr receivable. Bill: Dr payable · Cr money. The
     * difference between the money at today's rate and the receivable at the
     * invoice's rate is an exchange gain or loss.
     *
     * @return list<LineInput>
     */
    private function paymentLines(Entity $entity, MoneyAccount $account, GlAccount $settle, Invoice $invoice, BigDecimal $received, BigDecimal $rate, BigDecimal $amount, BigDecimal $cleared, bool $sales, string $description): array
    {
        $moneyFunctional = $this->support->functional($received, $rate, $entity);
        $lines = [
            new LineInput($account->glAccount, $sales, $account->currency_code, $received, $rate, $invoice->counterparty_id, $description, $moneyFunctional),
            new LineInput($settle, ! $sales, $invoice->currency_code, $amount, $this->impliedRate($cleared, $amount), $invoice->counterparty_id, $description, $cleared),
        ];
        // Debits minus credits must net to zero; the FX line takes the rest.
        $debits = $sales ? $moneyFunctional : $cleared;
        $credits = $sales ? $cleared : $moneyFunctional;
        $fx = $this->support->fxLine($entity, $credits->minus($debits), 'Exchange difference on '.$invoice->number);
        if ($fx !== null) {
            $lines[] = $fx;
        }

        return $lines;
    }

    private function impliedRate(BigDecimal $functional, BigDecimal $amount): BigDecimal
    {
        return $functional->dividedBy($amount, Money::SCALE, RoundingMode::HalfUp);
    }

    private function settle(Invoice $invoice, BigDecimal $amount, bool $final): void
    {
        $invoice->forceFill([
            'paid_total' => (string) Money::of($invoice->paid_total)->plus($amount),
            'status' => $final ? InvoiceStatus::Paid : InvoiceStatus::Issued,
        ])->save();
    }

    /** Above the approval limit a bill is recorded by a second person (four-eyes). */
    private function assertBillApproval(Invoice $invoice, BigDecimal $rate, User $user): void
    {
        $threshold = $invoice->entity->expense_approval_threshold;
        if ($threshold === null) {
            return;
        }
        $expense = $invoice->lines->filter(fn (InvoiceLine $l) => $l->account->type === AccountType::Expense)
            ->reduce(fn (BigDecimal $c, InvoiceLine $l) => $c->plus(Money::of($l->net)), BigDecimal::zero());
        $functional = Money::convert($expense, $rate, $invoice->entity->functional_currency);
        if (! $functional->isGreaterThan((string) $threshold)) {
            return;
        }
        $approver = $user->can(Permission::FinanceApprove->value, $invoice->entity_id)
            && $user->id !== $invoice->created_by && $user->id !== $invoice->updated_by;
        if (! $approver) {
            throw new LedgerException(__('This bill is above the approval limit: someone else with approval rights must record it.'));
        }
    }

    /** The company's intercompany revenue or expense account (4800 / 6850 in the template). */
    public static function intercompanyAccount(Entity $entity, AccountType $type): GlAccount
    {
        ChartOfAccounts::ensureFor($entity);

        return GlAccount::query()->where('entity_id', $entity->id)->where('type', $type)->where('is_intercompany', true)
            ->where('is_postable', true)->where('is_active', true)->whereNull('counterpart_entity_id')->orderBy('code')->first()
            ?? throw new LedgerException(__(':entity has no active intercompany :type account.', ['entity' => $entity->code, 'type' => $type === AccountType::Revenue ? 'revenue' : 'expense']));
    }

    /** The buyer's side of an intercompany invoice: an issued bill, numbered in its series. */
    private function mirrorBill(Invoice $invoice, User $user): Invoice
    {
        $buyer = $invoice->partnerEntity;
        $expense = self::intercompanyAccount($buyer, AccountType::Expense);
        $bill = new Invoice([
            'entity_id' => $buyer->id, 'kind' => InvoiceKind::Purchase, 'partner_entity_id' => $invoice->entity_id,
            'currency_code' => $invoice->currency_code, 'issue_date' => $invoice->issue_date->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(), 'supply_date' => $invoice->supply_date?->toDateString(),
            'reference' => $invoice->number, 'notes' => $invoice->notes,
        ]);
        $bill->forceFill([
            'number' => $this->numbering->next($buyer, Numbering::PURCHASE, $invoice->issue_date->year),
            'status' => InvoiceStatus::Issued, 'parties' => $invoice->parties,
            'subtotal' => $invoice->subtotal, 'tax_total' => $invoice->tax_total, 'total' => $invoice->total,
            'created_by' => $user->id, 'updated_by' => $user->id, 'issued_by' => $user->id, 'issued_at' => now(),
        ])->save();
        foreach ($invoice->lines as $line) {
            $bill->lines()->create([
                ...$line->only(['position', 'description', 'quantity', 'unit_price', 'tax_name', 'tax_kind', 'tax_rate', 'net', 'tax']),
                // The buyer's own chart: intercompany expense, and no reverse-charge self-assessment.
                'gl_account_id' => $expense->id, 'tax_rate_id' => null,
                'tax_kind' => $line->tax_kind === TaxKind::ReverseCharge ? TaxKind::OutOfScope : $line->tax_kind,
            ]);
        }

        return $bill;
    }

    /**
     * Seller and buyer as printed, frozen at issue.
     *
     * @return array{seller: array<string, string|null>, buyer: array<string, string|null>}
     */
    private function parties(Invoice $invoice): array
    {
        $company = fn (Entity $e) => [
            'name' => $e->legal_name ?? $e->name, 'address' => $e->address, 'country' => $e->country,
            'registration_number' => $e->registration_number, 'tax_id' => $e->tax_id, 'vat_id' => $e->vat_id, 'email' => $e->email,
        ];
        $other = $invoice->partnerEntity !== null ? $company($invoice->partnerEntity) : [
            'name' => $invoice->counterparty?->name, 'address' => $invoice->counterparty?->address, 'country' => $invoice->counterparty?->country,
            'registration_number' => null, 'tax_id' => $invoice->counterparty?->tax_id, 'vat_id' => null, 'email' => $invoice->counterparty?->email,
        ];
        $us = $company($invoice->entity);

        return $invoice->kind === InvoiceKind::Sales ? ['seller' => $us, 'buyer' => $other] : ['seller' => $other, 'buyer' => $us];
    }

    private function entryDescription(Invoice $invoice): string
    {
        $what = $invoice->kind === InvoiceKind::Sales ? 'Invoice' : 'Bill';
        $ref = $invoice->kind === InvoiceKind::Purchase && $invoice->reference !== null ? ' ('.$invoice->reference.')' : '';

        return "{$what} {$invoice->number}{$ref} — ".$invoice->partnerName();
    }
}
