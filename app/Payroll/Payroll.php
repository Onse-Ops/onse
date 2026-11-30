<?php

namespace App\Payroll;

use App\Crypto\CategoriseTransaction;
use App\Enums\JournalType;
use App\Enums\PayrollStatus;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollPaymentItem;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Payroll workflow: draft → submitted → approved (accrual posted) → paid.
 * The only writer of payroll runs, lines and payments; it posts through the
 * Ledger, so the books and the run can never disagree.
 *
 *   Accrual, per line (line currency, rate at the period end):
 *     Dr Salaries / Contractor fees   gross
 *     Cr Taxes payable                deduction
 *     Cr Salaries payable (person)    net
 *     Dr Employer taxes               employer_tax
 *     Cr Taxes payable                employer_tax
 *   Payment (batch, one money account):
 *     Dr Salaries payable (person)    settled, at the accrual's value
 *     Cr Money account                paid, at the payment-date rate
 *     ± FX gains/losses               the difference
 */
final class Payroll
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly OperationSupport $support,
        private readonly PayrollCalculator $calculator,
        private readonly CategoriseTransaction $categorise,
    ) {}

    public function draft(Entity $entity, CarbonImmutable $month, ?User $user): PayrollRun
    {
        return DB::transaction(function () use ($entity, $month, $user) {
            $period = $month->startOfMonth()->startOfDay();
            if (PayrollRun::query()->where('entity_id', $entity->id)->whereDate('period', $period->toDateString())->exists()) {
                throw new LedgerException(__('A payroll for :month already exists.', ['month' => $period->format('Y-m')]), 'period');
            }

            $run = new PayrollRun(['entity_id' => $entity->id, 'period' => $period]);
            $run->created_by = $user?->id;
            try {
                $run->save();
            } catch (UniqueConstraintViolationException) {
                throw new LedgerException(__('A payroll for :month already exists.', ['month' => $period->format('Y-m')]), 'period');
            }

            $this->fill($run);

            return $run;
        });
    }

    /**
     * Recalculate drafted bases (keeps overrides, bonuses and manual lines;
     * drops untouched lines that no longer apply).
     */
    public function regenerate(PayrollRun $run): void
    {
        DB::transaction(function () use ($run) {
            $run = $this->lockRun($run);
            $this->assertEditable($run);
            $this->fill($run);
        });
    }

    /** @param array<string, mixed> $input */
    public function updateLine(PayrollLine $line, array $input): PayrollLine
    {
        return DB::transaction(function () use ($line, $input) {
            $run = $this->lockRun($line->run);
            $this->assertEditable($run);
            $currency = $line->currency_code;

            $values = [];
            foreach (['bonus', 'allowance', 'deduction', 'employer_tax'] as $field) {
                $values[$field] = $this->component($input[$field] ?? '0', $field, $currency);
            }
            $base = filled($input['base'] ?? null) ? $this->component($input['base'], 'base', $currency) : null;

            $line->fill([
                ...array_map(fn (BigDecimal $v) => Money::str($v), $values),
                'base' => Money::str($base ?? Money::of($line->computed_base)),
                'base_overridden' => $base !== null && ! $base->isEqualTo($line->computed_base),
                'note' => $input['note'] ?? null,
            ]);
            // "Nothing to enter this month" (no hours or deliverables): kept on recalculation.
            if (array_key_exists('skipped', $input)) {
                $line->skipped = (bool) $input['skipped'];
            }
            $this->assertNonNegativeNet($line);
            $line->save();

            return $line;
        });
    }

    /** A manual line: an engagement without drafted pay (e.g. a one-off). */
    public function addLine(PayrollRun $run, Engagement $engagement, string $currency): PayrollLine
    {
        return DB::transaction(function () use ($run, $engagement, $currency) {
            $run = $this->lockRun($run);
            $this->assertEditable($run);
            if ($engagement->entity_id !== $run->entity_id) {
                throw new LedgerException(__('Choose an engagement of this entity.'), 'engagement_id');
            }
            if ($run->lines()->where('engagement_id', $engagement->id)->where('currency_code', $currency)->exists()) {
                throw new LedgerException(__('This person already has a line in :currency.', ['currency' => $currency]), 'engagement_id');
            }

            return $run->lines()->create([
                'person_id' => $engagement->person_id,
                'engagement_id' => $engagement->id,
                'kind' => $engagement->type->value === 'contractor' ? 'contractor' : 'salary',
                'currency_code' => $currency,
                'payout_method' => $engagement->person->payout_details['crypto_address'] ?? null ? 'crypto' : 'bank',
                'calculation' => 'Added manually',
            ]);
        });
    }

    public function removeLine(PayrollLine $line): void
    {
        DB::transaction(function () use ($line) {
            $this->assertEditable($this->lockRun($line->run));
            if ($line->paymentItems()->exists()) {
                throw new LedgerException(__('This line has payment history. Set its amounts to zero instead.'), 'run');
            }
            $line->delete();
        });
    }

    public function submit(PayrollRun $run, User $user): void
    {
        DB::transaction(function () use ($run, $user) {
            $run = $this->lockRun($run);
            $this->assertStatus($run, PayrollStatus::Draft);
            $lines = $run->lines()->with(['engagement', 'person'])->orderBy('id')->get();
            if (! $lines->contains(fn (PayrollLine $l) => $l->gross()->isPositive() || Money::of($l->employer_tax)->isPositive())) {
                throw new LedgerException(__('The payroll has nothing to pay.'), 'run');
            }
            // Hourly / per-deliverable pay left at zero would silently skip the person.
            $missing = $lines->filter(fn (PayrollLine $l) => $this->awaitsInput($l, $run));
            if ($missing->isNotEmpty()) {
                throw new LedgerException(__('Enter the amounts for :names, or tick “Nothing to enter this month” on their lines.', [
                    'names' => $missing->map(fn (PayrollLine $l) => $l->person->displayName())->unique()->implode(', '),
                ]), 'run');
            }

            $run->status = PayrollStatus::Submitted;
            $run->submitted_by = $user->id;
            $run->submitted_at = now();
            $run->save();
        });
    }

    public function returnToDraft(PayrollRun $run): void
    {
        DB::transaction(function () use ($run) {
            $run = $this->lockRun($run);
            $this->assertStatus($run, PayrollStatus::Submitted);
            $run->status = PayrollStatus::Draft;
            $run->submitted_by = null;
            $run->submitted_at = null;
            $run->save();
        });
    }

    /** Approve and post the accrual. */
    public function approve(PayrollRun $run, User $user): PayrollRun
    {
        return DB::transaction(function () use ($run, $user) {
            $run = $this->lockRun($run);
            $this->assertStatus($run, PayrollStatus::Submitted);
            $this->assertPayUnchanged($run);
            $entity = $run->entity;
            $date = $run->periodEnd();
            // Rates are known up to today; an early approval uses today's.
            $rateDate = $date->greaterThan(CarbonImmutable::today()) ? CarbonImmutable::today() : $date;
            $expense = ['salary' => ChartOfAccounts::system($entity, 'salaries_expense'), 'contractor' => ChartOfAccounts::system($entity, 'contractor_expense')];
            $payable = ChartOfAccounts::system($entity, 'salaries_payable');
            $taxes = ChartOfAccounts::system($entity, 'taxes_payable');
            $employerTax = ChartOfAccounts::system($entity, 'employer_tax_expense');

            $lines = [];
            foreach ($run->lines()->with('person')->orderBy('id')->get() as $line) {
                $rate = $this->support->rate($line->currency_code, $entity, $rateDate, null, 'run');
                $line->accrual_rate = Money::str($rate);
                $line->save();

                $f = fn (BigDecimal $v) => Money::convert($v, $rate, $entity->functional_currency);
                $name = $line->person->displayName();
                $desc = "Payroll {$run->label()} — {$name}";
                $gross = $line->gross();
                $deduction = Money::of($line->deduction);
                $net = $line->net();
                $tax = Money::of($line->employer_tax);
                $c = $line->currency_code;

                if ($gross->isPositive()) {
                    $lines[] = new LineInput($expense[$line->kind] ?? $expense['salary'], true, $c, $gross, $rate, null, $desc, $f($gross), $line->person_id);
                }
                if ($deduction->isPositive()) {
                    $lines[] = new LineInput($taxes, false, $c, $deduction, $rate, null, "{$desc}: withheld", $f($deduction), $line->person_id);
                }
                if ($net->isPositive()) {
                    // net = gross − deduction exactly in functional too, so the entry balances.
                    $lines[] = new LineInput($payable, false, $c, $net, $rate, null, $desc, $f($gross)->minus($f($deduction)), $line->person_id);
                }
                if ($tax->isPositive()) {
                    $lines[] = new LineInput($employerTax, true, $c, $tax, $rate, null, "{$desc}: employer taxes", $f($tax), $line->person_id);
                    $lines[] = new LineInput($taxes, false, $c, $tax, $rate, null, "{$desc}: employer taxes", $f($tax), $line->person_id);
                }
            }

            $entry = $this->ledger->createDraft($entity, $date, "Payroll {$run->label()}", JournalType::PayrollAccrual, $lines, $user, ['source' => 'payroll', 'payroll_run_id' => $run->id]);
            $this->ledger->post($entry, $user);

            $run->accrual_entry_id = $entry->id;
            $run->status = PayrollStatus::Approved;
            $run->approved_by = $user->id;
            $run->approved_at = now();
            $run->save();
            // Nothing owed to anyone (employer taxes only): already settled.
            $this->refreshPaidStatus($run);

            return $run;
        });
    }

    /**
     * Undo an approval: reverses the accrual. Only before any payment (a run
     * settled at approval, e.g. all withheld, is "paid" without payments).
     */
    public function reopen(PayrollRun $run, User $user): void
    {
        DB::transaction(function () use ($run, $user) {
            $run = $this->lockRun($run);
            if ($run->status !== PayrollStatus::Paid) {
                $this->assertStatus($run, PayrollStatus::Approved);
            }
            if ($run->payments()->whereNull('reversed_at')->exists()) {
                throw new LedgerException(__('Reverse the payments first.'), 'run');
            }

            if ($run->accrualEntry !== null) {
                $this->ledger->reverse($run->accrualEntry, $this->reversalDate($run->accrualEntry), $user, 'Payroll reopened');
            }
            $run->lines()->update(['accrual_rate' => null]);
            $run->accrual_entry_id = null;
            $run->status = PayrollStatus::Draft;
            $run->approved_by = null;
            $run->approved_at = null;
            $run->paid_at = null;
            $run->submitted_by = null;
            $run->submitted_at = null;
            $run->save();
        });
    }

    /**
     * Pay lines from one money account (posted at once).
     *
     * @param  list<array{line_id: int, paid: mixed, settled?: mixed}>  $items
     */
    public function pay(PayrollRun $run, MoneyAccount $account, CarbonImmutable $date, array $items, User $user, ?string $reference = null, mixed $rate = null, ?int $walletTransactionId = null): PayrollPayment
    {
        return DB::transaction(function () use ($run, $account, $date, $items, $user, $reference, $rate, $walletTransactionId) {
            $run = $this->lockRun($run);
            $this->assertStatus($run, PayrollStatus::Approved);
            $entity = $run->entity;
            $account = $this->support->moneyAccount($account->id, $entity, 'money_account_id');
            $currency = $account->currency_code;
            if ($items === []) {
                throw new LedgerException(__('Choose at least one person to pay.'), 'items');
            }

            $payable = ChartOfAccounts::system($entity, 'salaries_payable');
            $lines = [];
            $rows = [];
            $totalPaid = BigDecimal::zero();
            $cleared = BigDecimal::zero();

            $seen = [];
            foreach ($items as $i => $item) {
                if (isset($seen[(int) $item['line_id']])) {
                    throw new LedgerException(__('Each person once per payment.'), "items.{$i}.line_id");
                }
                $seen[(int) $item['line_id']] = true;
                $line = $run->lines()->with('person')->whereKey((int) $item['line_id'])->first();
                if ($line === null) {
                    throw new LedgerException(__('Choose people of this payroll.'), "items.{$i}.line_id");
                }
                $paid = $this->support->positiveAmount($item['paid'] ?? null, "items.{$i}.paid", $currency);
                $settled = $line->currency_code === $currency
                    ? $paid
                    : $this->support->positiveAmount($item['settled'] ?? null, "items.{$i}.settled", $line->currency_code);

                $alreadyItems = $line->paymentItems()->whereHas('payment', fn ($q) => $q->whereNull('reversed_at'))->get();
                $remaining = $line->net()->minus($alreadyItems->reduce(fn (BigDecimal $c, PayrollPaymentItem $p) => $c->plus($p->settled), BigDecimal::zero()));
                if ($settled->isGreaterThan($remaining)) {
                    throw new LedgerException(__('More than the :amount :currency still owed.', ['amount' => (string) $remaining->strippedOfTrailingZeros(), 'currency' => $line->currency_code]), "items.{$i}.".($line->currency_code === $currency ? 'paid' : 'settled'));
                }

                $accrualRate = Money::of((string) $line->accrual_rate);
                $booked = Money::convert($line->gross(), $accrualRate, $entity->functional_currency)
                    ->minus(Money::convert(Money::of($line->deduction), $accrualRate, $entity->functional_currency));
                $left = $booked->minus($alreadyItems->reduce(fn (BigDecimal $c, PayrollPaymentItem $p) => $c->plus($p->functional), BigDecimal::zero()));
                // The final payment clears exactly what is left of the accrual;
                // partial ones never clear more than that (rounding).
                // A partial payment leaves at least one minor unit for the last one.
                $minor = Money::minorUnit($entity->functional_currency);
                $functional = $settled->isEqualTo($remaining)
                    ? $left
                    : BigDecimal::min(Money::convert($settled, $accrualRate, $entity->functional_currency), $left->minus($minor));
                $functional = BigDecimal::max($functional, BigDecimal::zero());

                if ($functional->isPositive()) {
                    $lines[] = new LineInput($payable, true, $line->currency_code, $settled, $accrualRate, null, "Payroll {$run->label()} — {$line->person->displayName()}", $functional, $line->person_id);
                }
                $rows[] = ['payroll_line_id' => $line->id, 'paid' => Money::str($paid), 'settled' => Money::str($settled), 'functional' => Money::str($functional)];
                $totalPaid = $totalPaid->plus($paid);
                $cleared = $cleared->plus($functional);
            }

            $payRate = $this->support->rate($currency, $entity, $date, $rate);
            // Never below one minor unit (a cent of USD is still a posting in EUR);
            // any difference goes to FX below.
            $credit = BigDecimal::max(Money::convert($totalPaid, $payRate, $entity->functional_currency), Money::minorUnit($entity->functional_currency));
            $lines[] = new LineInput($account->glAccount, false, $currency, $totalPaid, $payRate, null, "Payroll {$run->label()}", $credit);

            $diff = $cleared->minus($credit);
            if (! $diff->isZero()) {
                // Paid less in functional terms than accrued = gain (credit), more = loss (debit).
                $lines[] = new LineInput(ChartOfAccounts::system($entity, 'fx_gain_loss'), $diff->isNegative(), $entity->functional_currency, $diff->abs(), BigDecimal::one(), null, "Payroll {$run->label()}: exchange difference", $diff->abs());
            }

            $entry = $this->ledger->createDraft($entity, $date->startOfDay(), "Payroll {$run->label()} payment", JournalType::PayrollPayment, $lines, $user, ['source' => 'payroll', 'payroll_run_id' => $run->id]);
            $this->ledger->post($entry, $user);

            $payment = PayrollPayment::query()->create([
                'payroll_run_id' => $run->id,
                'journal_entry_id' => $entry->id,
                'money_account_id' => $account->id,
                'date' => $date->toDateString(),
                'reference' => $reference,
                'created_by' => $user->id,
            ]);
            $payment->items()->createMany($rows);

            if ($walletTransactionId !== null) {
                $tx = $this->matchable($account, $walletTransactionId);
                if (! BigDecimal::of($tx->amount)->isEqualTo($totalPaid) || $tx->currency_code !== $currency) {
                    throw new LedgerException(__('The transfer was :amount :currency; the payment is :paid.', ['amount' => (string) BigDecimal::of($tx->amount)->strippedOfTrailingZeros(), 'currency' => $tx->currency_code, 'paid' => (string) $totalPaid->strippedOfTrailingZeros()]), 'wallet_transaction_id');
                }
                $this->categorise->linkForPayroll($tx, $entry, $user);
                $payment->wallet_transaction_id = $tx->id;
                $payment->save();
            }

            $this->refreshPaidStatus($run);
            activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['payment_id' => $payment->id, 'entry' => $entry->number])->event('paid')->log('paid');

            return $payment;
        });
    }

    public function reversePayment(PayrollPayment $payment, User $user): void
    {
        DB::transaction(function () use ($payment, $user) {
            $run = $this->lockRun($payment->run);
            /** @var PayrollPayment $payment */
            $payment = PayrollPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->reversed_at !== null) {
                throw new LedgerException(__('This payment is already reversed.'), 'payment');
            }

            // Back to the inbox only if it is still linked to this payment.
            $tx = $payment->walletTransaction;
            if ($tx !== null && $tx->journal_entry_id === $payment->journal_entry_id) {
                $this->categorise->reopen($tx, $user, fromPayroll: true);
            }
            $this->ledger->reverse($payment->journalEntry, $this->reversalDate($payment->journalEntry), $user, 'Payroll payment reversed');
            $payment->reversed_at = now();
            $payment->wallet_transaction_id = null;
            $payment->save();

            $this->refreshPaidStatus($run);
            activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['payment_id' => $payment->id])->event('payment_reversed')->log('payment_reversed');
        });
    }

    /**
     * Pending outgoing wallet transactions of this money account (to match a
     * crypto payout), newest first.
     *
     * @return Collection<int, WalletTransaction>
     */
    public function matchCandidates(MoneyAccount $account): Collection
    {
        return WalletTransaction::query()
            ->where('status', WalletTransaction::PENDING)
            ->where('direction', 'out')
            ->whereHas('walletToken', fn ($q) => $q->where('money_account_id', $account->id))
            ->latest('occurred_at')
            ->limit(50)
            ->get();
    }

    private function matchable(MoneyAccount $account, int $id): WalletTransaction
    {
        $tx = $this->matchCandidates($account)->firstWhere('id', $id)
            ?? WalletTransaction::query()->whereKey($id)->where('status', WalletTransaction::PENDING)->where('direction', 'out')
                ->whereHas('walletToken', fn ($q) => $q->where('money_account_id', $account->id))->first();

        if ($tx === null) {
            throw new LedgerException(__('Choose an unbooked outgoing transfer of this wallet.'), 'wallet_transaction_id');
        }

        return $tx;
    }

    /** Today, or the entry's own date when that is later (accruals sit at month end). */
    private function reversalDate(JournalEntry $entry): CarbonImmutable
    {
        $today = CarbonImmutable::today();

        return $entry->date->greaterThan($today) ? $entry->date->startOfDay() : $today;
    }

    private function refreshPaidStatus(PayrollRun $run): void
    {
        $open = $run->lines()->get()->contains(fn (PayrollLine $l) => $l->net()->minus($l->settled())->isPositive());
        $run->status = $open ? PayrollStatus::Approved : PayrollStatus::Paid;
        $run->paid_at = $open ? null : now();
        $run->save();
    }

    /** (Re)draft lines from the compensation history. */
    private function fill(PayrollRun $run): void
    {
        $month = $run->period;
        $engagements = PayrollCalculator::payableEngagements($month)->with('person')->where('entity_id', $run->entity_id)->get();
        $keep = [];

        foreach ($engagements as $engagement) {
            foreach ($this->calculator->forEngagement($engagement, $month) as $row) {
                /** @var PayrollLine $line */
                $line = $run->lines()->firstOrNew(['engagement_id' => $engagement->id, 'currency_code' => $row['currency']]);
                $line->fill([
                    'person_id' => $engagement->person_id,
                    'compensation_id' => $row['compensation_id'],
                    'kind' => $row['kind'],
                    'payout_method' => $row['payout_method'],
                    'computed_base' => Money::str($row['base']),
                    'calculation' => $row['calculation'],
                ]);
                if (! $line->base_overridden) {
                    $line->base = Money::str($row['base']);
                }
                $line->save();
                $keep[] = $line->id;
            }
        }

        // Drafted lines that no longer apply go, unless someone touched them.
        $run->lines()->whereNotIn('id', $keep)->whereNotNull('compensation_id')->get()
            ->filter(fn (PayrollLine $l) => ! $l->paymentItems()->exists() && ! $l->base_overridden && ! $l->skipped && Money::of($l->bonus)->plus($l->allowance)->plus($l->deduction)->plus($l->employer_tax)->isZero() && $l->note === null && $l->invoice_path === null)
            ->each->delete();
    }

    /**
     * The pay records may have changed since the run was calculated (between
     * drafting and approval): approve only what the records still say. The
     * engagements are locked first, so a pay change cannot slip in between
     * this check and the posting (pay edits take the same lock).
     */
    private function assertPayUnchanged(PayrollRun $run): void
    {
        $lines = $run->lines()->with(['engagement', 'person'])->whereNotNull('engagement_id')->whereNotNull('compensation_id')->orderBy('id')->get();
        foreach ($lines->pluck('engagement_id')->unique()->sort()->values() as $engagementId) {
            CompensationUsage::lock((int) $engagementId);
        }

        $changed = $lines->filter(function (PayrollLine $line) use ($run) {
            if ($line->engagement === null) {
                return false;
            }
            $row = collect($this->calculator->forEngagement($line->engagement->refresh(), $run->period))->firstWhere('currency', $line->currency_code);

            return $row === null || ! $row['base']->isEqualTo(Money::of($line->computed_base));
        });
        if ($changed->isNotEmpty()) {
            throw new LedgerException(__('The pay of :names changed after this payroll was calculated. Return it to draft and recalculate.', [
                'names' => $changed->map(fn (PayrollLine $l) => $l->person->displayName())->unique()->implode(', '),
            ]), 'run');
        }
    }

    /**
     * A drafted line with pay to be entered by hand (hourly, daily, per
     * deliverable) that nobody entered or confirmed empty ("nothing to enter
     * this month"). With a calculated part too, the hand-entered part goes
     * into the base, so the base must differ from the calculated one.
     */
    private function awaitsInput(PayrollLine $line, PayrollRun $run): bool
    {
        if ($line->engagement === null || $line->compensation_id === null || $line->skipped || $line->base_overridden) {
            return false;
        }
        if (! Money::of($line->computed_base)->isPositive() && ($line->gross()->isPositive() || Money::of($line->employer_tax)->isPositive())) {
            return false;
        }

        return $this->calculator->needsInput($line->engagement, $run->period, $line->currency_code);
    }

    private function component(mixed $value, string $field, string $currency): BigDecimal
    {
        $amount = $this->support->amount($value === null || $value === '' ? '0' : $value, $field, $currency);
        if ($amount->isNegative()) {
            throw new LedgerException(__('Enter a positive amount (deductions are subtracted for you).'), $field);
        }

        return $amount;
    }

    private function assertNonNegativeNet(PayrollLine $line): void
    {
        if ($line->net()->isNegative()) {
            throw new LedgerException(__('Deductions cannot exceed the gross pay.'), 'deduction');
        }
    }

    private function lockRun(PayrollRun $run): PayrollRun
    {
        /** @var PayrollRun $locked */
        $locked = PayrollRun::query()->with(['entity', 'accrualEntry'])->whereKey($run->id)->lockForUpdate()->firstOrFail();

        return $locked;
    }

    private function assertEditable(PayrollRun $run): void
    {
        if (! $run->status->isEditable()) {
            throw new LedgerException(__('Only a draft payroll can be changed. Return it to draft first.'), 'run');
        }
    }

    private function assertStatus(PayrollRun $run, PayrollStatus $expected): void
    {
        if ($run->status !== $expected) {
            throw new LedgerException(__('This payroll is :status.', ['status' => mb_strtolower($run->status->label())]), 'run');
        }
    }
}
