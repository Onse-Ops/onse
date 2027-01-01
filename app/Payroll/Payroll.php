<?php

namespace App\Payroll;

use App\Crypto\Address;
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
use App\Models\PayrollRefund;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Modules\Module;
use App\Modules\Modules;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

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

    /**
     * Delete a draft payroll (e.g. drafted by mistake, or with nobody to
     * pay). One with payment history (approved, paid, then reopened) stays:
     * its reversed payments are part of the books' story. Attached invoices
     * go with it.
     */
    public function deleteDraft(PayrollRun $run, User $user): void
    {
        DB::transaction(function () use ($run, $user) {
            $run = $this->lockRun($run);
            $this->assertStatus($run, PayrollStatus::Draft);
            if ($run->payments()->exists()) {
                throw new LedgerException(__('This payroll has payment history and is kept. Set its amounts to zero instead.'), 'run');
            }

            $files = $run->lines()->whereNotNull('invoice_path')->pluck('invoice_path')->all();
            activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['entity_id' => $run->entity_id, 'period' => $run->label(), 'lines' => $run->lines()->count()])->event('deleted')->log('deleted');
            $run->lines()->delete();
            $run->delete();

            DB::afterCommit(fn () => $files === [] ? null : Storage::disk((string) config('filesystems.documents'))->delete($files));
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
            $lines = [];
            foreach ($run->lines()->with('person')->orderBy('id')->get() as $line) {
                $rate = $this->support->rate($line->currency_code, $entity, $rateDate, null, 'run');
                $line->accrual_rate = Money::str($rate);
                $this->snapshotPayout($line);
                $line->save();
                array_push($lines, ...$this->accrualLines($run, $line, $rate));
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
     * The accrual of one line at `$rate`: cost (gross, employer taxes)
     * against salaries payable (net) and taxes payable (withheld, employer).
     *
     * @return list<LineInput>
     */
    private function accrualLines(PayrollRun $run, PayrollLine $line, BigDecimal $rate): array
    {
        $entity = $run->entity;
        $expense = $line->kind === 'contractor' ? ChartOfAccounts::system($entity, 'contractor_expense') : ChartOfAccounts::system($entity, 'salaries_expense');
        $payable = ChartOfAccounts::system($entity, 'salaries_payable');
        $taxes = ChartOfAccounts::system($entity, 'taxes_payable');

        $f = fn (BigDecimal $v) => Money::convert($v, $rate, $entity->functional_currency);
        $desc = "Payroll {$run->label()} — {$line->person->displayName()}";
        $gross = $line->gross();
        $deduction = Money::of($line->deduction);
        $net = $line->net();
        $tax = Money::of($line->employer_tax);
        $c = $line->currency_code;

        $lines = [];
        if ($gross->isPositive()) {
            $lines[] = new LineInput($expense, true, $c, $gross, $rate, null, $desc, $f($gross), $line->person_id);
        }
        if ($deduction->isPositive()) {
            $lines[] = new LineInput($taxes, false, $c, $deduction, $rate, null, "{$desc}: withheld", $f($deduction), $line->person_id);
        }
        if ($net->isPositive()) {
            // net = gross − deduction exactly in functional too, so the entry balances.
            $lines[] = new LineInput($payable, false, $c, $net, $rate, null, $desc, $f($gross)->minus($f($deduction)), $line->person_id);
        }
        if ($tax->isPositive()) {
            $employerTax = ChartOfAccounts::system($entity, 'employer_tax_expense');
            $lines[] = new LineInput($employerTax, true, $c, $tax, $rate, null, "{$desc}: employer taxes", $f($tax), $line->person_id);
            $lines[] = new LineInput($taxes, false, $c, $tax, $rate, null, "{$desc}: employer taxes", $f($tax), $line->person_id);
        }

        return $lines;
    }

    /**
     * Correct a line of an approved payroll that nothing was paid on yet:
     * the base is recalculated from the current pay records (unless typed),
     * and a correcting entry swaps the line's old accrual for the new one at
     * the same rate, dated at the period end. Paid lines stay untouched.
     *
     * @param  array<string, mixed>  $input  base, bonus, allowance, deduction, employer_tax, note
     */
    public function correctLine(PayrollLine $line, array $input, User $user): PayrollLine
    {
        return DB::transaction(function () use ($line, $input, $user) {
            $run = $this->lockRun($line->run);
            $this->assertStatus($run, PayrollStatus::Approved);
            /** @var PayrollLine $line */
            $line = PayrollLine::query()->with(['person', 'engagement'])->whereKey($line->id)->where('payroll_run_id', $run->id)->lockForUpdate()->firstOrFail();
            if ($line->paymentItems()->whereHas('payment', fn ($q) => $q->whereNull('reversed_at'))->exists()) {
                throw new LedgerException(__('This line has payments. Reverse them first to correct it.'), 'run');
            }
            $rate = Money::of((string) $line->accrual_rate);
            $old = $this->accrualLines($run, $line, $rate);

            // The pay records as they are now.
            if ($line->engagement !== null && $line->compensation_id !== null) {
                $row = collect($this->calculator->forEngagement($line->engagement, $run->period))->firstWhere('currency', $line->currency_code);
                $line->computed_base = Money::str($row['base'] ?? BigDecimal::zero());
                if ($row !== null) {
                    $line->compensation_id = $row['compensation_id'];
                    $line->calculation = $row['calculation'];
                }
            }
            $values = [];
            foreach (['bonus', 'allowance', 'deduction', 'employer_tax'] as $field) {
                $values[$field] = $this->component($input[$field] ?? '0', $field, $line->currency_code);
            }
            $base = filled($input['base'] ?? null) ? $this->component($input['base'], 'base', $line->currency_code) : null;
            $line->fill([
                ...array_map(fn (BigDecimal $v) => Money::str($v), $values),
                'base' => Money::str($base ?? Money::of($line->computed_base)),
                'base_overridden' => $base !== null && ! $base->isEqualTo($line->computed_base),
                'note' => $input['note'] ?? $line->note,
            ]);
            $this->assertNonNegativeNet($line);
            $line->save();

            $new = $this->accrualLines($run, $line, $rate);
            $reversed = $this->flipped($old);
            $key = fn (array $ls) => array_map(fn (LineInput $l) => [$l->account->id, $l->debit, (string) $l->amount, (string) $l->functional], $ls);
            if ($key($old) !== $key($new)) {
                $entry = $this->ledger->createDraft($run->entity, $run->periodEnd(), "Payroll {$run->label()} correction — {$line->person->displayName()}", JournalType::PayrollAccrual, [...$reversed, ...$new], $user,
                    ['source' => 'payroll', 'payroll_run_id' => $run->id, 'payroll_line_id' => $line->id, 'correction' => true]);
                $this->ledger->post($entry, $user);
                activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['line_id' => $line->id, 'entry' => $entry->number])->event('line_corrected')->log('line_corrected');
            }

            $this->refreshPaidStatus($run);

            return $line;
        });
    }

    /**
     * Bring an approved payroll in line with the pay records without
     * reopening it: pay added since approval (a new currency, a new person)
     * becomes new lines, and unpaid lines take their recalculated base
     * (typed overrides and extras are kept). One correcting entry posts the
     * difference; paid lines are left as they are and reported.
     *
     * @return array{added: int, changed: int, paid: list<string>}
     */
    public function recalculateApproved(PayrollRun $run, User $user): array
    {
        return DB::transaction(function () use ($run, $user) {
            $run = $this->lockRun($run);
            // A paid run too: new pay makes it owe again.
            if ($run->status !== PayrollStatus::Paid) {
                $this->assertStatus($run, PayrollStatus::Approved);
            }
            $entity = $run->entity;
            $date = $run->periodEnd();
            $rateDate = $date->greaterThan(CarbonImmutable::today()) ? CarbonImmutable::today() : $date;

            $entries = [];
            $added = 0;
            $changed = 0;
            $paid = [];
            $engagements = PayrollCalculator::payableEngagements($run->period)->with('person')->where('entity_id', $run->entity_id)->get();
            foreach ($engagements as $engagement) {
                CompensationUsage::lock($engagement->id);
                foreach ($this->calculator->forEngagement($engagement, $run->period) as $row) {
                    /** @var PayrollLine|null $line */
                    $line = $run->lines()->with('person')->where('engagement_id', $engagement->id)->where('currency_code', $row['currency'])->first();

                    if ($line === null) {
                        if (! $row['base']->isPositive()) {
                            continue;
                        }
                        $line = $run->lines()->create([
                            'person_id' => $engagement->person_id,
                            'engagement_id' => $engagement->id,
                            'compensation_id' => $row['compensation_id'],
                            'kind' => $row['kind'],
                            'currency_code' => $row['currency'],
                            'payout_method' => $row['payout_method'],
                            'computed_base' => Money::str($row['base']),
                            'base' => Money::str($row['base']),
                            'calculation' => $row['calculation'],
                        ]);
                        // Column defaults (bonus, deductions… = 0) for the accrual below.
                        $line->refresh()->load('person');
                        $rate = $this->support->rate($line->currency_code, $entity, $rateDate, null, 'run');
                        $line->accrual_rate = Money::str($rate);
                        $this->snapshotPayout($line);
                        $line->save();
                        array_push($entries, ...$this->accrualLines($run, $line, $rate));
                        $added++;

                        continue;
                    }

                    if ($row['base']->isEqualTo(Money::of($line->computed_base))) {
                        continue;
                    }
                    if ($line->paymentItems()->whereHas('payment', fn ($q) => $q->whereNull('reversed_at'))->exists()) {
                        $paid[] = $line->person->displayName();

                        continue;
                    }
                    $rate = Money::of((string) $line->accrual_rate);
                    $old = $this->accrualLines($run, $line, $rate);
                    $line->fill([
                        'compensation_id' => $row['compensation_id'],
                        'computed_base' => Money::str($row['base']),
                        'calculation' => $row['calculation'],
                    ]);
                    if (! $line->base_overridden) {
                        $line->base = Money::str($row['base']);
                    }
                    $this->assertNonNegativeNet($line);
                    $line->save();
                    array_push($entries, ...$this->flipped($old), ...$this->accrualLines($run, $line, $rate));
                    $changed++;
                }
            }

            // Lines still owed pay to the details approved now.
            foreach ($run->lines()->with('person')->get() as $line) {
                if ($line->net()->minus($line->settled())->isPositive() && $line->payout_snapshot !== null
                    && $line->payout_snapshot['seal'] !== $line->person->payout_seal) {
                    $this->snapshotPayout($line);
                    $line->save();
                }
            }

            if ($entries !== []) {
                $entry = $this->ledger->createDraft($entity, $date, "Payroll {$run->label()} recalculation", JournalType::PayrollAccrual, $entries, $user,
                    ['source' => 'payroll', 'payroll_run_id' => $run->id, 'correction' => true]);
                $this->ledger->post($entry, $user);
                activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['added' => $added, 'changed' => $changed, 'entry' => $entry->number])->event('recalculated')->log('recalculated');
            }
            $this->refreshPaidStatus($run);

            return ['added' => $added, 'changed' => $changed, 'paid' => array_values(array_unique($paid))];
        });
    }

    /**
     * @param  list<LineInput>  $lines
     * @return list<LineInput>
     */
    private function flipped(array $lines): array
    {
        return array_map(fn (LineInput $l) => new LineInput($l->account, ! $l->debit, $l->currency, $l->amount, $l->rate, $l->counterpartyId, $l->description, $l->functional, $l->personId), $lines);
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
            // Corrections of approved lines go with it.
            // (Filtered here: JSON comparison differs between Postgres and SQLite.)
            $corrections = JournalEntry::query()->where('entity_id', $run->entity_id)->where('type', JournalType::PayrollAccrual)
                ->whereKeyNot($run->accrual_entry_id ?? 0)->whereNull('reversal_of_id')->whereDoesntHave('reversedBy')->get()
                ->filter(fn (JournalEntry $e) => (int) ($e->meta['payroll_run_id'] ?? 0) === $run->id && (isset($e->meta['payroll_line_id']) || ! empty($e->meta['correction'])));
            foreach ($corrections as $correction) {
                if ($correction->isPosted()) {
                    $this->ledger->reverse($correction, $this->reversalDate($correction), $user, 'Payroll reopened');
                }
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
     * `$owedBack`: the matched transfer was larger than the pay (sent by
     * mistake); the extra is booked as owed back by the one person paid
     * (1350, their sub-ledger) until refunds clear it.
     *
     * @param  list<array{line_id: int, paid: mixed, settled?: mixed}>  $items
     */
    public function pay(PayrollRun $run, MoneyAccount $account, CarbonImmutable $date, array $items, User $user, ?string $reference = null, mixed $rate = null, ?int $walletTransactionId = null, bool $owedBack = false, bool $otherAddress = false): PayrollPayment
    {
        return DB::transaction(function () use ($run, $account, $date, $items, $user, $reference, $rate, $walletTransactionId, $owedBack, $otherAddress) {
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
            $paidLines = [];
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
                $paidLine = $line;
                $paidLines[] = $line;
                $rows[] = ['payroll_line_id' => $line->id, 'paid' => Money::str($paid), 'settled' => Money::str($settled), 'functional' => Money::str($functional)];
                $totalPaid = $totalPaid->plus($paid);
                $cleared = $cleared->plus($functional);
            }

            // The transfer is checked first: an overpayment changes the entry.
            $tx = $walletTransactionId !== null ? $this->matchable($account, $walletTransactionId) : null;
            // A matched transfer is the payment: it happened on the chain's date.
            if ($tx !== null) {
                $date = $this->chainDay($tx);
            }
            $excess = BigDecimal::zero();
            if ($tx !== null) {
                $sent = BigDecimal::of($tx->amount);
                if ($owedBack && $tx->currency_code === $currency && $sent->isGreaterThan($totalPaid)) {
                    if (count($rows) !== 1) {
                        throw new LedgerException(__('Pay one person when part of the transfer is to be paid back.'), 'items');
                    }
                    $excess = $sent->minus($totalPaid);
                } elseif (! $sent->isEqualTo($totalPaid) || $tx->currency_code !== $currency) {
                    throw new LedgerException(__('The transfer was :amount :currency; the payment is :paid.', ['amount' => (string) $sent->strippedOfTrailingZeros(), 'currency' => $tx->currency_code, 'paid' => (string) $totalPaid->strippedOfTrailingZeros()]), 'wallet_transaction_id');
                }
            }
            $mismatch = $tx !== null ? $this->assertPaidToApproved($tx, $paidLines, $otherAddress) : [];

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

            $excessFunctional = null;
            if ($excess->isPositive()) {
                $excessFunctional = BigDecimal::max(Money::convert($excess, $payRate, $entity->functional_currency), Money::minorUnit($entity->functional_currency));
                $lines[] = new LineInput(ChartOfAccounts::system($entity, 'owed_by_individuals'), true, $currency, $excess, $payRate, null, "Payroll {$run->label()} — overpaid, owed back by {$paidLine->person->displayName()}", $excessFunctional, $paidLine->person_id);
                $lines[] = new LineInput($account->glAccount, false, $currency, $excess, $payRate, null, "Payroll {$run->label()} — overpaid", $excessFunctional);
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
                'overpaid' => $excessFunctional !== null ? Money::str($excess) : null,
                'overpaid_functional' => $excessFunctional !== null ? Money::str($excessFunctional) : null,
                'overpaid_person_id' => $excessFunctional !== null ? $paidLine->person_id : null,
            ]);
            $payment->items()->createMany($rows);

            if ($tx !== null) {
                $this->categorise->linkForPayroll($tx, $entry, $user);
                $payment->wallet_transaction_id = $tx->id;
                $payment->save();
            }

            $this->refreshPaidStatus($run);
            activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['payment_id' => $payment->id, 'entry' => $entry->number])->event('paid')->log('paid');
            if ($tx !== null && $mismatch !== []) {
                activity('payroll')->causedBy($user)->performedOn($run)
                    ->withProperties(['payment_id' => $payment->id, 'to' => $tx->to_address, 'person_ids' => $mismatch])
                    ->event('paid_to_other_address')->log('paid_to_other_address');
            }

            return $payment;
        });
    }

    /**
     * The person paid back (part of) what a payment sent them too much.
     * Clears 1350 at the rate of the overpayment; the last refund clears
     * exactly what is left, and a different rate today is an FX difference.
     */
    public function refund(PayrollPayment $payment, MoneyAccount $account, CarbonImmutable $date, mixed $amount, User $user, mixed $rate = null, ?int $walletTransactionId = null): PayrollRefund
    {
        return DB::transaction(function () use ($payment, $account, $date, $amount, $user, $rate, $walletTransactionId) {
            $run = $this->lockRun($payment->run);
            /** @var PayrollPayment $payment */
            $payment = PayrollPayment::query()->with(['moneyAccount', 'overpaidPerson'])->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $entity = $run->entity;
            $owed = $payment->owedBack();
            if (! $owed->isPositive() || $payment->overpaid === null || $payment->overpaidPerson === null) {
                throw new LedgerException(__('Nothing is owed back on this payment.'), 'payment');
            }
            $currency = $payment->moneyAccount->currency_code;
            $account = $this->support->moneyAccount($account->id, $entity, 'money_account_id');
            if ($account->currency_code !== $currency) {
                throw new LedgerException(__('Choose a :currency account: the refund is in the currency that was overpaid.', ['currency' => $currency]), 'money_account_id');
            }

            $tx = $walletTransactionId !== null ? $this->matchable($account, $walletTransactionId, 'in') : null;
            if ($tx !== null) {
                $date = $this->chainDay($tx);
            }
            $value = $tx !== null ? BigDecimal::of($tx->amount) : $this->support->positiveAmount($amount, 'amount', $currency);
            if ($tx !== null && $amount !== null && $amount !== '' && ! $this->support->positiveAmount($amount, 'amount', $currency)->isEqualTo($value)) {
                throw new LedgerException(__('The transfer was :amount :currency.', ['amount' => (string) $value->strippedOfTrailingZeros(), 'currency' => $currency]), 'amount');
            }
            // A matched transfer may bring back a little more than owed (the
            // sender added their fee…): the rest is other income. Typed
            // amounts never exceed what is owed.
            $extra = BigDecimal::zero();
            if ($value->isGreaterThan($owed)) {
                if ($tx === null) {
                    throw new LedgerException(__('More than the :amount :currency owed back.', ['amount' => (string) $owed->strippedOfTrailingZeros(), 'currency' => $currency]), 'amount');
                }
                $extra = $value->minus($owed);
            }
            $applied = $value->minus($extra);

            // What this refund clears of 1350, in functional currency.
            $clearedBefore = $payment->refunds()->whereNull('reversed_at')->get()
                ->reduce(fn (BigDecimal $c, PayrollRefund $r) => $c->plus(BigDecimal::of($r->functional)), BigDecimal::zero());
            $left = BigDecimal::of((string) $payment->overpaid_functional)->minus($clearedBefore);
            $minor = Money::minorUnit($entity->functional_currency);
            $originalRate = BigDecimal::of((string) $payment->overpaid_functional)->dividedBy(BigDecimal::of((string) $payment->overpaid), 18, RoundingMode::HalfUp);
            $cleared = $applied->isEqualTo($owed)
                ? $left
                : BigDecimal::min(Money::convert($applied, $originalRate, $entity->functional_currency), $left->minus($minor));
            $cleared = BigDecimal::max($cleared, $minor);

            $refundRate = $this->support->rate($currency, $entity, $date, $rate);
            $received = BigDecimal::max(Money::convert($value, $refundRate, $entity->functional_currency), $minor);
            $person = $payment->overpaidPerson;

            $lines = [
                new LineInput($account->glAccount, true, $currency, $value, $refundRate, null, "Refund of payroll overpayment — {$person->displayName()}", $received),
                new LineInput(ChartOfAccounts::system($entity, 'owed_by_individuals'), false, $currency, $applied, $originalRate, null, "Refund of payroll overpayment — {$person->displayName()}", $cleared, $person->id),
            ];
            $extraFunctional = BigDecimal::zero();
            if ($extra->isPositive()) {
                $extraFunctional = BigDecimal::max(Money::convert($extra, $refundRate, $entity->functional_currency), $minor);
                $lines[] = new LineInput(ChartOfAccounts::system($entity, 'other_income'), false, $currency, $extra, $refundRate, null, "Refund of payroll overpayment — {$person->displayName()}: received above what was owed", $extraFunctional);
            }
            $diff = $received->minus($cleared)->minus($extraFunctional);
            if (! $diff->isZero()) {
                // Received more in functional terms than was owed = gain (credit).
                $lines[] = new LineInput(ChartOfAccounts::system($entity, 'fx_gain_loss'), $diff->isNegative(), $entity->functional_currency, $diff->abs(), BigDecimal::one(), null, 'Refund of payroll overpayment: exchange difference', $diff->abs());
            }

            $entry = $this->ledger->createDraft($entity, $date->startOfDay(), "Payroll {$run->label()} overpayment refund", JournalType::PayrollPayment, $lines, $user, ['source' => 'payroll', 'payroll_run_id' => $run->id]);
            $this->ledger->post($entry, $user);

            $refund = PayrollRefund::query()->create([
                'payroll_payment_id' => $payment->id,
                'journal_entry_id' => $entry->id,
                'money_account_id' => $account->id,
                'date' => $date->toDateString(),
                'amount' => Money::str($applied),
                'functional' => Money::str($cleared),
                'created_by' => $user->id,
            ]);

            if ($tx !== null) {
                $this->categorise->linkForPayroll($tx, $entry, $user);
                $refund->wallet_transaction_id = $tx->id;
                $refund->save();
            }

            activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['payment_id' => $payment->id, 'refund_id' => $refund->id, 'entry' => $entry->number])->event('refunded')->log('refunded');

            return $refund;
        });
    }

    public function reverseRefund(PayrollRefund $refund, User $user): void
    {
        DB::transaction(function () use ($refund, $user) {
            $run = $this->lockRun($refund->payment->run);
            /** @var PayrollRefund $refund */
            $refund = PayrollRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->reversed_at !== null) {
                throw new LedgerException(__('This refund is already reversed.'), 'refund');
            }

            $tx = $refund->walletTransaction;
            if ($tx !== null && $tx->journal_entry_id === $refund->journal_entry_id) {
                $this->categorise->reopen($tx, $user, fromPayroll: true);
            }
            $this->ledger->reverse($refund->journalEntry, $this->reversalDate($refund->journalEntry), $user, 'Payroll refund reversed');
            $refund->reversed_at = now();
            $refund->wallet_transaction_id = null;
            $refund->save();

            activity('payroll')->causedBy($user)->performedOn($run)->withProperties(['refund_id' => $refund->id])->event('refund_reversed')->log('refund_reversed');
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
            if ($payment->refunds()->whereNull('reversed_at')->exists()) {
                throw new LedgerException(__('Reverse the refunds of this payment first.'), 'payment');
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
    public function matchCandidates(MoneyAccount $account, string $direction = 'out'): Collection
    {
        if (! Modules::on(Module::Crypto)) {
            return new Collection;
        }

        return WalletTransaction::query()
            ->where('status', WalletTransaction::PENDING)
            ->where('direction', $direction)
            ->whereHas('walletToken', fn ($q) => $q->where('money_account_id', $account->id))
            ->latest('occurred_at')
            ->limit(50)
            ->get();
    }

    /**
     * Keep the person's approved payout details on the line, refusing details
     * changed or moved outside the app (PayoutSeal).
     */
    private function snapshotPayout(PayrollLine $line): void
    {
        if (! $line->person->payoutIntact()) {
            throw new LedgerException(__('The payout details of :name failed the integrity check: they were changed outside the app. Ask them to submit their details again and approve them before running payroll.', ['name' => $line->person->displayName()]), 'run');
        }
        $line->snapshotPayout();
    }

    /**
     * A matched transfer went to the address approved for each person paid.
     * Paying elsewhere needs `$otherAddress` (said on purpose); details that
     * fail the integrity check are never used.
     *
     * @param  list<PayrollLine>  $lines
     * @return list<int> people paid somewhere else than approved
     */
    private function assertPaidToApproved(WalletTransaction $tx, array $lines, bool $otherAddress): array
    {
        $mismatch = [];
        foreach ($lines as $line) {
            if (! $line->payoutIntact()) {
                throw new LedgerException(__('The payout details of :name failed the integrity check: they were changed outside the app. Ask them to submit their details again and approve them.', ['name' => $line->person->displayName()]), 'wallet_transaction_id');
            }
            $address = $line->payoutDetails()['crypto_address'] ?? null;
            if (blank($address) || ! Address::equals((string) $tx->to_address, (string) $address)) {
                if (! $otherAddress) {
                    throw new LedgerException(blank($address)
                        ? __(':name has no approved crypto address, and this transfer went to :to. Confirm that you paid this address on purpose.', ['name' => $line->person->displayName(), 'to' => $tx->to_address])
                        : __('This transfer went to :to, not to the address approved for :name (:address). Confirm that you paid this address on purpose.', ['to' => $tx->to_address, 'name' => $line->person->displayName(), 'address' => $address]), 'other_address');
                }
                $mismatch[] = $line->person_id;
            }
        }

        return $mismatch;
    }

    /** The day a transfer happened, in the books' time zone. */
    private function chainDay(WalletTransaction $tx): CarbonImmutable
    {
        return CarbonImmutable::parse($tx->occurred_at)->setTimezone((string) config('app.timezone'))->startOfDay();
    }

    private function matchable(MoneyAccount $account, int $id, string $direction = 'out'): WalletTransaction
    {
        if (! Modules::on(Module::Crypto)) {
            throw new LedgerException(__('Crypto wallets are turned off.'), 'wallet_transaction_id');
        }
        $tx = WalletTransaction::query()->whereKey($id)->where('status', WalletTransaction::PENDING)->where('direction', $direction)
            ->whereHas('walletToken', fn ($q) => $q->where('money_account_id', $account->id))->first();

        if ($tx === null) {
            throw new LedgerException($direction === 'in'
                ? __('Choose an unbooked incoming transfer of this wallet.')
                : __('Choose an unbooked outgoing transfer of this wallet.'), 'wallet_transaction_id');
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
