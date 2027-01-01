<?php

namespace App\Commitments;

use App\Enums\InvoiceStatus;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\BankImportRow;
use App\Models\Commitment;
use App\Models\ExpectedPayment;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\WalletTransaction;
use App\Modules\Module;
use App\Modules\Modules;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds the bank line, wallet transfer or invoice behind an expected
 * payment. It confirms by itself only when one line fits one payment and
 * something names the other side (the counterparty, or whoever this
 * commitment was paid to before); amount and date alone are a suggestion.
 * It never books anything.
 */
final class PaymentMatcher
{
    /** Charges come a little early or, over weekends and retries, late. Short enough for monthly dates not to overlap. */
    public const DAYS_BEFORE = 5;

    public const DAYS_AFTER = 15;

    private const INVOICE_DAYS = 10;

    private const LOOKBACK_DAYS = 120;

    /** In the same currency a fee or rounding; across currencies the card's own rate. */
    private const SAME_CURRENCY = '0.01';

    private const OTHER_CURRENCY = '0.06';

    /** Words that say nothing about who it is. */
    private const NOISE = ['the', 'gmbh', 'ltd', 'limited', 'inc', 'llc', 'corp', 'company', 'group', 'bank', 'payment', 'monthly', 'subscription', 'service', 'services'];

    public function __construct(private readonly ExchangeRates $rates, private readonly ExpectedPayments $expected) {}

    /**
     * After new data: never lets a failure reach the import or sync that called it.
     *
     * @param  list<int>|null  $moneyAccountIds
     */
    public static function runAfterCommit(?array $moneyAccountIds): void
    {
        self::afterCommit(fn (self $m) => $m->run($moneyAccountIds));
    }

    /** An invoice brings no new line: only its counterparty's payments are looked at, not the statements. */
    public static function invoiceChangedAfterCommit(Invoice $invoice): void
    {
        $counterpartyId = $invoice->counterparty_id;
        if ($counterpartyId !== null) {
            self::afterCommit(function (self $m) use ($counterpartyId) {
                $m->linkInvoices([$counterpartyId]);
                $m->unmatched(null, $counterpartyId)->each(fn (ExpectedPayment $p) => $m->settleFromBooks($p));
            });
        }
    }

    /** A draft was posted: the payment it books, if it is a commitment's, is made. */
    public static function entryPostedAfterCommit(JournalEntry $entry): void
    {
        self::afterCommit(function (self $m) use ($entry) {
            ExpectedPayment::query()->with(['commitment.lastEntry.reversedBy', 'journalEntry.reversedBy'])
                ->where(fn (Builder $q) => $q->where('journal_entry_id', $entry->id)
                    ->orWhereHas('commitment', fn (Builder $c) => $c->where('last_entry_id', $entry->id)))
                ->get()->each(fn (ExpectedPayment $p) => $m->settleFromBooks($p));
        });
    }

    /**
     * The one way in from other modules, so they needn't ask whether
     * commitments are on.
     *
     * @param  \Closure(self): void  $work
     */
    private static function afterCommit(\Closure $work): void
    {
        DB::afterCommit(function () use ($work) {
            if (! Modules::on(Module::Commitments)) {
                return;
            }
            try {
                $work(app(self::class));
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /** @param  list<int>|null  $moneyAccountIds  null = all */
    public function run(?array $moneyAccountIds = null): void
    {
        $this->linkInvoices(array_values(Commitment::query()->whereNotNull('counterparty_id')
            ->when($moneyAccountIds !== null, fn (Builder $q) => $q->whereIn('money_account_id', $moneyAccountIds))
            ->distinct()->pluck('counterparty_id')->all()));
        $this->releaseMisbooked($moneyAccountIds);
        $payments = $this->unmatched($moneyAccountIds);
        if ($payments->isEmpty()) {
            return;
        }

        foreach ($payments as $p) {
            $this->settleFromBooks($p);
        }
        foreach ($this->fits($payments, sureOnly: true) as [$payment, $lines]) {
            if (count($lines) === 1) {
                $this->expected->confirmByLine($payment, $lines[0]);
            }
        }
    }

    /**
     * Lines that could be an open payment but aren't sure enough, closest first.
     *
     * @param  Collection<int, ExpectedPayment>  $payments
     * @return array<int, list<PaymentLine>> by payment id
     */
    public function suggestions(Collection $payments): array
    {
        $out = [];
        // An abandoned payment must not make every view read years of statements.
        $oldest = CarbonImmutable::today()->subDays(self::LOOKBACK_DAYS);
        foreach ($this->fits($payments->filter(fn (ExpectedPayment $p) => $p->status === ExpectedPayment::OPEN && $p->due_on->greaterThanOrEqualTo($oldest)), sureOnly: false) as [$p, $lines]) {
            usort($lines, fn (PaymentLine $a, PaymentLine $b) => abs($a->date->diffInDays($p->due_on)) <=> abs($b->date->diffInDays($p->due_on)));
            $out[$p->id] = array_slice($lines, 0, 3);
        }

        return $out;
    }

    /** The line, if it could be this payment (a person picked it). */
    public function candidate(ExpectedPayment $p, string $kind, int $id): ?PaymentLine
    {
        foreach ($this->suggestions(collect([$p]))[$p->id] ?? [] as $line) {
            if ($line->kind === $kind && $line->id === $id) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Payments the matcher confirmed by a line that a person then booked as
     * someone else's.
     *
     * @param  list<int>|null  $moneyAccountIds
     */
    private function releaseMisbooked(?array $moneyAccountIds): void
    {
        ExpectedPayment::query()->with(['commitment', 'bankRow.moneyAccount', 'bankRow.journalEntry.lines', 'walletTransaction.walletToken', 'walletTransaction.journalEntry.lines'])
            ->where('status', ExpectedPayment::PAID)->whereNull('resolved_by')
            ->whereDate('due_on', '>=', CarbonImmutable::today()->subDays(self::LOOKBACK_DAYS)->toDateString())
            ->where(fn (Builder $q) => $q->whereHas('bankRow', fn (Builder $r) => $r->whereNotNull('journal_entry_id'))
                ->orWhereHas('walletTransaction', fn (Builder $t) => $t->whereNotNull('journal_entry_id')))
            ->whereHas('commitment', fn (Builder $c) => $c->whereNotNull('counterparty_id')
                ->when($moneyAccountIds !== null, fn (Builder $w) => $w->whereIn('money_account_id', $moneyAccountIds)))
            ->get()->each(function (ExpectedPayment $p) {
                $line = self::lineOf($p);
                if ($line !== null && $this->bookedForAnother($p->commitment, $line)) {
                    $this->expected->releaseLine($p);
                }
            });
    }

    private static function lineOf(ExpectedPayment $p): ?PaymentLine
    {
        return match (true) {
            $p->bankRow !== null => PaymentLine::fromBank($p->bankRow),
            $p->walletTransaction !== null => PaymentLine::fromWallet($p->walletTransaction),
            default => null,
        };
    }

    private function bookedForAnother(Commitment $c, PaymentLine $line): bool
    {
        return $line->counterpartyIds !== [] && $c->counterparty_id !== null && ! in_array($c->counterparty_id, $line->counterpartyIds, true);
    }

    /**
     * Payments whose money we haven't seen: open ones, and ones a person
     * confirmed before the statement came. Ones undone by a person are never
     * confirmed (ExpectedPayments refuses), but still compete for a line.
     *
     * @param  list<int>|null  $moneyAccountIds
     * @return Collection<int, ExpectedPayment>
     */
    private function unmatched(?array $moneyAccountIds, ?int $counterpartyId = null): Collection
    {
        return ExpectedPayment::query()->with(['commitment' => fn ($q) => $q->with(['counterparty', 'moneyAccount', 'lastEntry.reversedBy']), 'journalEntry.reversedBy'])
            ->whereIn('status', [ExpectedPayment::OPEN, ExpectedPayment::PAID])
            ->whereNull('bank_import_row_id')->whereNull('wallet_transaction_id')
            // As far ahead as they are laid out: a bill can be paid well before its date.
            ->whereDate('due_on', '<=', CarbonImmutable::today()->addDays(ExpectedPayments::HORIZON_DAYS)->toDateString())
            ->whereDate('due_on', '>=', CarbonImmutable::today()->subDays(self::LOOKBACK_DAYS)->toDateString())
            ->when($moneyAccountIds !== null, fn (Builder $q) => $q->whereHas('commitment', fn (Builder $c) => $c->whereIn('money_account_id', $moneyAccountIds)))
            ->when($counterpartyId !== null, fn (Builder $q) => $q->whereHas('commitment', fn (Builder $c) => $c->where('counterparty_id', $counterpartyId)))
            ->orderBy('due_on')->orderBy('id')->get()->toBase();
    }

    /**
     * Each payment with the lines that fit it. With `sureOnly`, only lines
     * that name the other side and fit no other payment.
     *
     * @param  Collection<int, ExpectedPayment>  $payments
     * @return list<array{ExpectedPayment, list<PaymentLine>}>
     */
    private function fits(Collection $payments, bool $sureOnly): array
    {
        if ($payments->isEmpty()) {
            return [];
        }
        $lines = $this->lines($payments);
        $known = $sureOnly ? $this->knownParties($payments) : [];
        $byPayment = [];
        $claims = [];
        foreach ($payments as $p) {
            foreach ($lines[$p->commitment->money_account_id] ?? [] as $line) {
                if (! $this->fitsPayment($p, $line) || ($sureOnly && (! $this->names($p->commitment, $line, $known[$p->commitment_id] ?? [])
                    // Booked as the payment of an invoice this one doesn't come as.
                    || ($line->invoiceId !== null && $line->invoiceId !== $p->invoice_id)))) {
                    continue;
                }
                $byPayment[$p->id][] = $line;
                $claims[$line->key()] = ($claims[$line->key()] ?? 0) + 1;
            }
        }

        $out = [];
        foreach ($payments as $p) {
            $found = $byPayment[$p->id] ?? [];
            // Two same-priced subscriptions of one vendor: a person says which.
            if ($found === [] || ($sureOnly && array_filter($found, fn (PaymentLine $l) => $claims[$l->key()] > 1) !== [])) {
                continue;
            }
            $out[] = [$p, $found];
        }

        return $out;
    }

    /**
     * Money that moved around the payments' dates and pays nothing yet.
     *
     * @param  Collection<int, ExpectedPayment>  $payments
     * @return array<int, list<PaymentLine>> by money account id
     */
    private function lines(Collection $payments): array
    {
        $accounts = $payments->map(fn (ExpectedPayment $p) => $p->commitment->money_account_id)->unique()->values()->all();
        $from = $payments->min(fn (ExpectedPayment $p) => $p->due_on->toDateString());
        $to = $payments->max(fn (ExpectedPayment $p) => $p->due_on->toDateString());
        $from = CarbonImmutable::parse((string) $from)->subDays(self::DAYS_BEFORE);
        $to = CarbonImmutable::parse((string) $to)->addDays(self::DAYS_AFTER);

        $out = [];
        BankImportRow::query()->with(['moneyAccount:id,currency_code', 'journalEntry.lines'])
            ->whereIn('money_account_id', $accounts)->whereIn('status', ['pending', 'booked'])
            // Not lines dated ahead: that money hasn't moved yet.
            ->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->min(CarbonImmutable::today())->toDateString())
            ->whereNotExists(fn ($q) => $q->from('expected_payments')->whereColumn('expected_payments.bank_import_row_id', 'bank_import_rows.id'))
            ->orderBy('date')->orderBy('id')->get()
            ->each(function (BankImportRow $r) use (&$out) {
                $out[$r->money_account_id][] = PaymentLine::fromBank($r);
            });
        if (! Modules::on(Module::Crypto)) {
            return $out;
        }
        WalletTransaction::query()->with(['wallet', 'walletToken', 'journalEntry.lines'])
            ->whereHas('walletToken', fn (Builder $q) => $q->whereIn('money_account_id', $accounts))
            ->whereIn('status', [WalletTransaction::PENDING, WalletTransaction::CATEGORISED])->whereIn('direction', ['in', 'out'])->where('amount', '>', 0)
            ->where('occurred_at', '>=', $from->subDay())->where('occurred_at', '<=', $to->addDays(2))
            ->whereNotExists(fn ($q) => $q->from('expected_payments')->whereColumn('expected_payments.wallet_transaction_id', 'wallet_transactions.id'))
            ->orderBy('occurred_at')->orderBy('id')->get()
            ->each(function (WalletTransaction $t) use (&$out) {
                $line = PaymentLine::fromWallet($t);
                $out[$line->moneyAccountId][] = $line;
            });

        return $out;
    }

    private function fitsPayment(ExpectedPayment $p, PaymentLine $line): bool
    {
        $c = $p->commitment;
        if ($line->amount->isZero() || $line->amount->isPositive() !== ($c->type === 'income')) {
            return false;
        }
        if ($line->date->lessThan($p->due_on->subDays(self::DAYS_BEFORE)) || $line->date->greaterThan($p->due_on->addDays(self::DAYS_AFTER))) {
            return false;
        }
        // Booked as someone else's: not this one.
        if ($this->bookedForAnother($c, $line)) {
            return false;
        }

        return $this->fitsAmount($c, Money::of($p->amount), $p->currency_code, $line->amount->abs(), $line->currency, $line->date);
    }

    private function fitsAmount(Commitment $c, BigDecimal $expected, string $currency, BigDecimal $actual, string $actualCurrency, CarbonImmutable $day): bool
    {
        $low = $c->amount_min !== null ? Money::of($c->amount_min) : $expected;
        $high = $c->amount_max !== null ? Money::of($c->amount_max) : $expected;
        if ($currency !== $actualCurrency) {
            try {
                $rate = $this->rates->rate($currency, $actualCurrency, $day);
            } catch (MissingRateException) {
                return false;
            }
            $low = $low->multipliedBy($rate);
            $high = $high->multipliedBy($rate);
        }
        $slack = BigDecimal::of($currency === $actualCurrency ? self::SAME_CURRENCY : self::OTHER_CURRENCY);

        return $actual->isGreaterThanOrEqualTo($low->multipliedBy(BigDecimal::one()->minus($slack)))
            && $actual->isLessThanOrEqualTo($high->multipliedBy(BigDecimal::one()->plus($slack)));
    }

    /** @param  list<string>  $known  parties earlier payments of it went to */
    private function names(Commitment $c, PaymentLine $line, array $known): bool
    {
        if ($c->counterparty_id !== null && in_array($c->counterparty_id, $line->counterpartyIds, true)) {
            return true;
        }
        if ($line->party !== null && in_array($line->party, $known, true)) {
            return true;
        }
        if ($line->kind === PaymentLine::WALLET) {
            return false;
        }
        $words = self::words($line->text);
        // The vendor's first telling word ("Google" of "Google Ireland Limited")…
        $vendor = self::words((string) $c->counterparty?->name)[0] ?? null;
        if ($vendor !== null && mb_strlen($vendor) >= 4 && in_array($vendor, $words, true)) {
            return true;
        }
        // …or the commitment's whole name.
        $name = self::words($c->description);

        return $name !== [] && mb_strlen(implode('', $name)) >= 4 && array_diff($name, $words) === [];
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn (string $w) => mb_strlen($w) >= 2 && ! in_array($w, self::NOISE, true)));
    }

    /**
     * Whom each commitment's earlier payments went to, as the bank or chain names them.
     *
     * @param  Collection<int, ExpectedPayment>  $payments
     * @return array<int, list<string>> by commitment id
     */
    private function knownParties(Collection $payments): array
    {
        $out = [];
        ExpectedPayment::query()->with(['bankRow.moneyAccount', 'bankRow.journalEntry.lines', 'walletTransaction.wallet', 'walletTransaction.walletToken', 'walletTransaction.journalEntry.lines'])
            ->whereIn('commitment_id', $payments->pluck('commitment_id')->unique())
            ->where(fn (Builder $q) => $q->whereNotNull('bank_import_row_id')->orWhereNotNull('wallet_transaction_id'))
            ->get()->each(function (ExpectedPayment $p) use (&$out) {
                $line = self::lineOf($p);
                if ($line?->party !== null) {
                    $out[$p->commitment_id][] = $line->party;
                }
            });

        return $out;
    }

    /**
     * The vendor's bill (or our invoice) for the payment, so it isn't listed
     * and booked twice. Always over all accounts: the invoice doesn't say
     * which one pays it. A payment whose line came first counts too, while
     * that line isn't booked.
     *
     * @param  list<int>  $counterpartyIds
     */
    private function linkInvoices(array $counterpartyIds): void
    {
        // One cancelled since is no longer how it is paid.
        $this->expected->unlinkCancelledInvoices();
        if ($counterpartyIds === []) {
            return;
        }
        $today = CarbonImmutable::today();
        $from = $today->subDays(self::LOOKBACK_DAYS);
        $to = $today->addDays(ExpectedPayments::HORIZON_DAYS);
        $payments = ExpectedPayment::query()->with(['commitment', 'bankRow:id,status', 'walletTransaction:id,status'])
            ->whereIn('status', [ExpectedPayment::OPEN, ExpectedPayment::PAID])->whereNull('invoice_id')
            ->whereDate('due_on', '>=', $from->toDateString())->whereDate('due_on', '<=', $to->toDateString())
            ->whereHas('commitment', fn (Builder $c) => $c->whereIn('counterparty_id', $counterpartyIds))
            ->orderBy('due_on')->orderBy('id')->get();
        if ($payments->isEmpty()) {
            return;
        }
        $first = $from->subDays(self::INVOICE_DAYS)->toDateString();
        $last = $to->addDays(self::INVOICE_DAYS)->toDateString();
        $invoices = Invoice::query()->whereIn('counterparty_id', $counterpartyIds)
            ->where('type', 'invoice')->whereIn('status', [InvoiceStatus::Issued, InvoiceStatus::Paid])
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->whereDate('due_date', '>=', $first)->whereDate('due_date', '<=', $last))
                ->orWhere(fn (Builder $w) => $w->whereNull('due_date')->whereDate('issue_date', '>=', $first)->whereDate('issue_date', '<=', $last)))
            ->whereNotExists(fn ($q) => $q->from('expected_payments')->whereColumn('expected_payments.invoice_id', 'invoices.id'))
            ->get();
        $byPayment = [];
        $claims = [];
        foreach ($payments as $p) {
            $c = $p->commitment;
            foreach ($invoices as $i) {
                $day = CarbonImmutable::parse($i->due_date ?? $i->issue_date);
                if ($i->entity_id === $c->entity_id && $i->counterparty_id === $c->counterparty_id && ($i->kind->value === 'sales') === ($c->type === 'income')
                    && abs($day->diffInDays($p->due_on)) <= self::INVOICE_DAYS
                    // No rates exist for days ahead.
                    && $this->fitsAmount($c, Money::of($p->amount), $p->currency_code, Money::of($i->total), $i->currency_code, $day->min($today))) {
                    $byPayment[$p->id][] = $i->id;
                    $claims[$i->id] = ($claims[$i->id] ?? 0) + 1;
                }
            }
        }
        foreach ($payments as $p) {
            $found = $byPayment[$p->id] ?? [];
            // Its line is booked: the invoice is another cost, or one to sort out by hand.
            $booked = ($p->bankRow !== null && $p->bankRow->status !== 'pending')
                || ($p->walletTransaction !== null && $p->walletTransaction->status !== WalletTransaction::PENDING);
            if (! $booked && count($found) === 1 && $claims[$found[0]] === 1) {
                $this->expected->linkInvoice($p, $found[0]);
            }
        }
    }

    /** Its invoice was paid in the books, or its own draft was posted. */
    private function settleFromBooks(ExpectedPayment $p): void
    {
        if ($p->manual_only) {
            return;
        }
        if ($p->invoice_id !== null) {
            $invoice = $p->status === ExpectedPayment::OPEN ? Invoice::query()->with('payments')->find($p->invoice_id) : null;
            if ($invoice?->status === InvoiceStatus::Paid) {
                $day = $invoice->payments->max(fn ($x) => $x->date->toDateString()) ?? $p->due_on->toDateString();
                $this->expected->confirmFromBooks($p, CarbonImmutable::parse((string) $day), null);
                $p->refresh();
            }

            return;
        }
        $entry = $p->status === ExpectedPayment::OPEN || $p->journal_entry_id === null ? $p->ownEntry() : null;
        if ($entry !== null && $entry->isPosted()) {
            $this->expected->confirmFromBooks($p, CarbonImmutable::parse($entry->date), $entry->id);
            $p->refresh();
        }
    }
}
