<?php

namespace App\Banking;

use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\JournalStatus;
use App\Enums\PayrollStatus;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\BankImportRow;
use App\Models\BankRule;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\PayrollLine;
use App\Models\PayrollPaymentItem;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Whether the money of a line may be in the books already, or belong to a
 * document that books it: an earlier copy of the line, an entry or draft, an
 * open invoice, salaries. Asked before a rule books with nobody looking, so
 * in doubt it says yes and a person decides. Loaded once for a set of lines
 * of one account.
 */
final class KnownMoney
{
    /** The same payment in another statement: booking and value dates differ by some days. */
    private const SAME_PAYMENT_DAYS = 5;

    /** A draft is dated when the payment is due; the bank may bring it this much later. */
    private const DRAFT_DAYS = 15;

    private const SAME_CURRENCY = '0.01';

    private const OTHER_CURRENCY = '0.06';

    /** @var Collection<int, BankImportRow> */
    private Collection $copies;

    /** @var Collection<int, JournalLine> */
    private Collection $recorded;

    /** @var Collection<int, Invoice> */
    private Collection $invoices;

    /** @var Collection<int, PayrollLine> */
    private Collection $salaries;

    /** @var Collection<int, PayrollPaymentItem> */
    private Collection $paidSalaries;

    /** @param Collection<int, BankImportRow> $rows at least one, of one import of $account */
    public function __construct(private readonly MoneyAccount $account, Collection $rows, private readonly ExchangeRates $rates)
    {
        $first = CarbonImmutable::parse($rows->min('date'));
        $last = CarbonImmutable::parse($rows->max('date'));
        $between = fn (int $before, int $after) => fn ($q) => $q->whereDate('date', '>=', $first->subDays($before))->whereDate('date', '<=', $last->addDays($after));

        $this->copies = BankImportRow::query()->where('money_account_id', $account->id)->where('status', '!=', 'ignored')
            ->whereNotIn('bank_import_id', $rows->pluck('bank_import_id')->unique())
            ->where($between(self::SAME_PAYMENT_DAYS, self::SAME_PAYMENT_DAYS))->get(['id', 'date', 'amount']);
        $this->recorded = JournalLine::query()->with('entry')->where('gl_account_id', $account->gl_account_id)
            ->whereHas('entry', fn ($q) => $q->where($between(self::DRAFT_DAYS, BankInbox::MATCH_WINDOW_DAYS))->whereNull('reversal_of_id')->whereDoesntHave('reversedBy'))
            // Entries other lines of this account stand for are theirs.
            ->whereNotIn('journal_entry_id', BankImportRow::query()->where('money_account_id', $account->id)->whereNotNull('journal_entry_id')->select('journal_entry_id'))
            ->get();
        $this->invoices = Invoice::query()->with('counterparty:id,name')->where('entity_id', $account->entity_id)->where('type', 'invoice')
            ->whereIn('status', [InvoiceStatus::Draft, InvoiceStatus::Issued])->get();
        $this->salaries = PayrollLine::query()->with(['person', 'paymentItems.payment'])
            ->whereHas('run', fn ($q) => $q->where('entity_id', $account->entity_id)->where('status', PayrollStatus::Approved))->get()
            ->filter(fn (PayrollLine $l) => self::owed($l)->isPositive())->values();
        $this->paidSalaries = PayrollPaymentItem::query()->with('payment')
            ->whereHas('payment', fn ($q) => $q->where('money_account_id', $account->id)->whereNull('reversed_at')->where($between(BankInbox::MATCH_WINDOW_DAYS, BankInbox::MATCH_WINDOW_DAYS)))->get();
    }

    public function has(BankImportRow $row, BankRule $rule): bool
    {
        $amount = BigDecimal::of($row->amount)->abs();
        $out = BigDecimal::of($row->amount)->isNegative();

        return $this->copies->contains(fn (BankImportRow $r) => BigDecimal::of($r->amount)->isEqualTo($row->amount) && self::days($r->date, $row->date) <= self::SAME_PAYMENT_DAYS)
            || $this->recorded->contains(fn (JournalLine $l) => $this->isRecordOf($l, $row, $rule, $amount, $out))
            || $this->invoices->contains(fn (Invoice $i) => $i->kind === ($out ? InvoiceKind::Purchase : InvoiceKind::Sales) && $this->mayPay($i, $row, $rule, $amount))
            || ($out && $this->isSalary($row, $amount));
    }

    private function isRecordOf(JournalLine $line, BankImportRow $row, BankRule $rule, BigDecimal $amount, bool $out): bool
    {
        if (! BigDecimal::of($out ? $line->credit : $line->debit)->isPositive()) {
            return false;
        }
        if ($line->entry->status !== JournalStatus::Draft) {
            return BigDecimal::of($line->amount)->isEqualTo($amount) && self::days($line->entry->date, $row->date) <= BankInbox::MATCH_WINDOW_DAYS;
        }

        $late = $line->entry->date->startOfDay()->diffInDays($row->date->startOfDay(), false);
        if ($late > self::DRAFT_DAYS || $late < -BankInbox::MATCH_WINDOW_DAYS) {
            return false;
        }

        // A draft waits for what the bank says: the amount may still change.
        return ($rule->counterparty_id !== null && $line->counterparty_id === $rule->counterparty_id)
            || self::close($amount, BigDecimal::of($line->amount), self::OTHER_CURRENCY);
    }

    private function mayPay(Invoice $invoice, BankImportRow $row, BankRule $rule, BigDecimal $amount): bool
    {
        // Less than asked (a part, a bank fee) still pays it: whom it is for says enough.
        if ($invoice->counterparty_id !== null && ($invoice->counterparty_id === $rule->counterparty_id || BankText::names($row, (string) $invoice->counterparty?->name))) {
            return true;
        }
        $due = Money::of($invoice->total)->minus(Money::of($invoice->paid_total));

        return $this->near($amount, $due, $invoice->currency_code, $row);
    }

    private function isSalary(BankImportRow $row, BigDecimal $amount): bool
    {
        return $this->salaries->contains(fn (PayrollLine $l) => BankText::has($row, BankText::key($l->person->legal_name))
                || BankText::has($row, BankText::key($l->person->displayName()))
                || $this->near($amount, self::owed($l), $l->currency_code, $row))
            || $this->paidSalaries->contains(fn (PayrollPaymentItem $i) => BigDecimal::of($i->paid)->isEqualTo($amount) && self::days($i->payment->date, $row->date) <= BankInbox::MATCH_WINDOW_DAYS);
    }

    private static function owed(PayrollLine $line): BigDecimal
    {
        return $line->paymentItems->filter(fn (PayrollPaymentItem $i) => $i->payment->reversed_at === null)
            ->reduce(fn (BigDecimal $left, PayrollPaymentItem $i) => $left->minus($i->settled), $line->net());
    }

    /** Whether the line's amount is about $other in $currency. Without a rate nobody can tell. */
    private function near(BigDecimal $amount, BigDecimal $other, string $currency, BankImportRow $row): bool
    {
        if ($currency === $this->account->currency_code) {
            return self::close($amount, $other, self::SAME_CURRENCY);
        }
        try {
            return self::close($amount, $other->multipliedBy($this->rates->rate($currency, $this->account->currency_code, $row->date)), self::OTHER_CURRENCY);
        } catch (MissingRateException) {
            return true;
        }
    }

    private static function close(BigDecimal $a, BigDecimal $b, string $share): bool
    {
        return $b->isPositive() && $a->minus($b)->abs()->isLessThanOrEqualTo($b->multipliedBy($share));
    }

    private static function days(CarbonImmutable $a, CarbonImmutable $b): float
    {
        return abs($a->startOfDay()->diffInDays($b->startOfDay(), false));
    }
}
