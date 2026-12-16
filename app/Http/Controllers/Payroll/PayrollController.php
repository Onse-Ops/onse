<?php

namespace App\Http\Controllers\Payroll;

use App\Crypto\Address;
use App\Enums\PayrollStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\Currency;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollPaymentItem;
use App\Models\PayrollRefund;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Payroll\PaymentMethods;
use App\Payroll\PayoutPlan;
use App\Payroll\Payroll;
use App\Payroll\PayrollCalculator;
use App\People\PeopleAccess;
use App\Support\CurrentEntity;
use App\Support\Pdf\SafePdf;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Payroll runs: payroll.view to read, .prepare to draft and submit,
 * .approve to post the accrual, .pay to record payments — all per entity.
 */
class PayrollController extends Controller
{
    public function __construct(private readonly Payroll $payroll) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::PayrollView), 403);
        $current = CurrentEntity::get($request);

        $runs = PayrollRun::query()->with(['entity:id,code,name', 'lines.paymentItems.payment', 'payments.refunds'])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::PayrollView)->select('id'))
            ->when($current && $user->can(Permission::PayrollView->value, $current), fn ($q) => $q->where('entity_id', $current->id))
            ->orderByDesc('period')->orderBy('entity_id')
            ->paginate(25)->withQueryString();

        return Inertia::render('payroll/index', [
            'runs' => $runs->through(fn (PayrollRun $r) => [
                'id' => $r->id,
                'entity' => $r->entity->code,
                'period' => $r->label(),
                'status' => $r->status->value,
                'statusLabel' => $r->status->label(),
                'people' => $r->lines->count(),
                'totals' => $this->totals($r->lines),
                'combined' => $this->combined($r),
                'progress' => $this->progress($r),
            ]),
            'entities' => Entity::query()->accessibleBy($user, Permission::PayrollPrepare)->selectable()->orderBy('code')->get(['id', 'code', 'name']),
            'defaults' => ['entityId' => CurrentEntity::id($request), 'month' => now()->format('Y-m')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        Gate::authorize(Permission::PayrollPrepare->value, (int) $data['entity_id']);

        $run = $this->call(fn () => $this->payroll->draft(Entity::query()->whereKey($data['entity_id'])->firstOrFail(), CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01'), $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payroll drafted from current pay.')]);

        return to_route('payroll.show', $run);
    }

    public function show(Request $request, PayrollRun $run, PayrollCalculator $calculator, PaymentMethods $methods, PayoutPlan $plan): Response
    {
        /** @var User $user */
        $user = $request->user();
        Gate::authorize(Permission::PayrollView->value, $run->entity_id);
        $run->load(['entity', 'lines.person', 'lines.engagement', 'lines.paymentItems.payment', 'payments.items.line.person', 'payments.moneyAccount', 'payments.overpaidPerson', 'payments.refunds.moneyAccount', 'payments.refunds.journalEntry:id,number', 'payments.journalEntry:id,number', 'accrualEntry:id,number', 'creator:id,name', 'approver:id,name']);
        $can = fn (Permission $p) => $user->can($p->value, $run->entity_id);
        $paysWith = $methods->forEntities([$run->entity_id])[$run->entity_id];
        // Paying: the accounts to pay from, each line's planned one, today's rates.
        $paying = ($run->status === PayrollStatus::Approved || $run->payments->contains(fn (PayrollPayment $p) => $p->owedBack()->isPositive())) && $can(Permission::PayrollPay);
        $accounts = $paying ? $plan->accounts($run) : collect();

        return Inertia::render('payroll/show', [
            'run' => [
                'id' => $run->id,
                'entity' => ['id' => $run->entity->id, 'code' => $run->entity->code, 'name' => $run->entity->name, 'currency' => $run->entity->functional_currency],
                'period' => $run->label(),
                'status' => $run->status->value,
                'statusLabel' => $run->status->label(),
                'progress' => $this->progress($run),
                'notes' => $run->notes,
                'accrualEntry' => $run->accrualEntry ? ['id' => $run->accrualEntry->id, 'number' => $run->accrualEntry->number] : null,
                'createdBy' => $run->creator?->name,
                'approvedBy' => $run->approver?->name,
                'approvedAt' => $run->approved_at?->toIso8601String(),
                'totals' => $this->totals($run->lines),
                'combined' => $this->combined($run),
                'lines' => $run->lines->sortBy(fn (PayrollLine $l) => $l->person->displayName())->map(fn (PayrollLine $l) => [
                    ...$line = $this->line($l, $withPayout = $can(Permission::PayrollPay) || PeopleAccess::can($user, $l->person, Permission::PeopleManage)),
                    // Still to pay, but not in a way this company can: say so before payday.
                    'payoutProblem' => $withPayout && ! $l->skipped && BigDecimal::of($line['remaining'])->isPositive()
                        ? (! $l->payoutIntact()
                            ? __('The payout details failed the integrity check: they were changed outside the app. Ask the person to submit them again.')
                            : PaymentMethods::problem($l->payout_method, $l->currency_code, $paysWith, $l->payoutDetails())
                                ?? ($l->payout_snapshot !== null && $l->payout_snapshot['seal'] !== $l->person->payout_seal
                                    ? __('Their payout details changed after this run was approved; it still pays the earlier ones. Recalculate to pay to the new details.')
                                    : null))
                        : null,
                    'payFromAccountId' => $paying ? $plan->accountFor($l, $accounts) : null,
                    // Hourly / per-deliverable pay: an amount to enter, or "nothing this month".
                    'entryRequired' => $run->status->isEditable() && $l->engagement !== null && $l->compensation_id !== null
                        && $calculator->needsInput($l->engagement, $run->period, $l->currency_code),
                ])->values(),
                'payments' => $run->payments->sortByDesc('id')->map(fn (PayrollPayment $p) => [
                    'id' => $p->id,
                    'date' => $p->date->toDateString(),
                    'account' => $p->moneyAccount->name,
                    'currency' => $p->moneyAccount->currency_code,
                    'entry' => ['id' => $p->journal_entry_id, 'number' => $p->journalEntry->number],
                    'reference' => $p->reference,
                    'reversed' => $p->reversed_at !== null,
                    'matched' => $p->wallet_transaction_id !== null,
                    'overpaid' => $p->overpaid !== null ? $this->str($p->overpaid) : null,
                    'owedBack' => $p->overpaid !== null ? $this->str((string) $p->owedBack()) : null,
                    'overpaidPerson' => $p->overpaidPerson?->displayName(),
                    'refunds' => $p->refunds->sortBy('id')->map(fn (PayrollRefund $r) => [
                        'id' => $r->id,
                        'date' => $r->date->toDateString(),
                        'amount' => $this->str($r->amount),
                        'account' => $r->moneyAccount->name,
                        'entry' => ['id' => $r->journal_entry_id, 'number' => $r->journalEntry->number],
                        'reversed' => $r->reversed_at !== null,
                        'matched' => $r->wallet_transaction_id !== null,
                    ])->values(),
                    'items' => $p->items->map(fn (PayrollPaymentItem $i) => [
                        'person' => $i->line->person->displayName(),
                        'paid' => $this->str($i->paid),
                        'settled' => $this->str($i->settled),
                        'lineCurrency' => $i->line->currency_code,
                    ])->values(),
                ])->values(),
            ],
            // Also after the run is paid, while an overpayment is still owed back.
            'moneyAccounts' => $accounts,
            'lineDecimals' => Currency::query()->whereIn('code', $run->lines->pluck('currency_code')->unique())->pluck('decimals', 'code'),
            'payQuotes' => $paying ? $plan->quotes(array_values($run->lines->map(fn (PayrollLine $l) => $l->currency_code)->all()), $plan->currencies($accounts)) : [],
            'engagements' => $run->status->isEditable() && $can(Permission::PayrollPrepare)
                ? Engagement::query()->with('person')->where('entity_id', $run->entity_id)->orderBy('start_date')->get()
                    ->map(fn (Engagement $e) => ['id' => $e->id, 'label' => $e->person->displayName().' — '.$e->title])
                : [],
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->pluck('code'),
            'can' => [
                'prepare' => $can(Permission::PayrollPrepare),
                'approve' => $can(Permission::PayrollApprove),
                'pay' => $can(Permission::PayrollPay),
            ],
        ]);
    }

    public function regenerate(PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPrepare->value, $run->entity_id);
        $this->call(fn () => $this->payroll->regenerate($run));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pay recalculated.')]);

        return back();
    }

    public function storeLine(Request $request, PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPrepare->value, $run->entity_id);
        $data = $request->validate([
            'engagement_id' => ['required', 'integer'],
            'currency_code' => ['required', 'string', 'exists:currencies,code'],
        ]);
        $engagement = Engagement::query()->with('person')->whereKey($data['engagement_id'])->where('entity_id', $run->entity_id)->first();
        if ($engagement === null) {
            throw (new LedgerException(__('Choose an engagement of this entity.'), 'engagement_id'))->toValidation();
        }

        $this->call(fn () => $this->payroll->addLine($run, $engagement, $data['currency_code']));

        return back();
    }

    public function updateLine(Request $request, PayrollLine $line): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPrepare->value, $line->run->entity_id);
        $data = $request->validate([
            'base' => ['nullable', 'string', 'max:40'],
            'bonus' => ['nullable', 'string', 'max:40'],
            'allowance' => ['nullable', 'string', 'max:40'],
            'deduction' => ['nullable', 'string', 'max:40'],
            'employer_tax' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
            'skipped' => ['sometimes', 'boolean'],
        ]);

        $this->call(fn () => $this->payroll->updateLine($line, $data));

        return back();
    }

    /** Recalculate an approved payroll from the pay records (new pay, unpaid lines). */
    public function recalculate(Request $request, PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollApprove->value, $run->entity_id);
        /** @var array{added: int, changed: int, paid: list<string>} $result */
        $result = $this->call(fn () => $this->payroll->recalculateApproved($run, $request->user()));
        $message = $result['added'] + $result['changed'] === 0
            ? __('Nothing to change: the payroll matches the pay records.')
            : __('Lines added: :added. Lines updated: :changed.', ['added' => $result['added'], 'changed' => $result['changed']]);
        if ($result['paid'] !== []) {
            $message .= ' '.__('Paid lines were left as they are: :names.', ['names' => implode(', ', $result['paid'])]);
        }
        Inertia::flash('toast', ['type' => $result['paid'] === [] ? 'success' : 'warning', 'message' => $message]);

        return back();
    }

    /** Correct an unpaid line of an approved payroll (posts a correcting entry). */
    public function correctLine(Request $request, PayrollLine $line): RedirectResponse
    {
        Gate::authorize(Permission::PayrollApprove->value, $line->run->entity_id);
        $data = $request->validate([
            'base' => ['nullable', 'string', 'max:40'],
            'bonus' => ['nullable', 'string', 'max:40'],
            'allowance' => ['nullable', 'string', 'max:40'],
            'deduction' => ['nullable', 'string', 'max:40'],
            'employer_tax' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $this->call(fn () => $this->payroll->correctLine($line, $data, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Line corrected.')]);

        return back();
    }

    public function destroyLine(PayrollLine $line): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPrepare->value, $line->run->entity_id);
        $this->call(fn () => $this->payroll->removeLine($line));

        return back();
    }

    public function destroy(Request $request, PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPrepare->value, $run->entity_id);
        $this->call(fn () => $this->payroll->deleteDraft($run, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payroll deleted.')]);

        return to_route('payroll.index');
    }

    public function submit(Request $request, PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPrepare->value, $run->entity_id);
        $this->call(fn () => $this->payroll->submit($run, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Submitted for approval.')]);

        return back();
    }

    public function returnToDraft(PayrollRun $run): RedirectResponse
    {
        abort_unless(Gate::any([Permission::PayrollPrepare->value, Permission::PayrollApprove->value], $run->entity_id), 403);
        $this->call(fn () => $this->payroll->returnToDraft($run));

        return back();
    }

    public function approve(Request $request, PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollApprove->value, $run->entity_id);
        $this->call(fn () => $this->payroll->approve($run, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Approved. The accrual is posted.')]);

        return back();
    }

    public function reopen(Request $request, PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollApprove->value, $run->entity_id);
        $this->call(fn () => $this->payroll->reopen($run, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Back to draft. The accrual was reversed.')]);

        return back();
    }

    public function pay(Request $request, PayrollRun $run): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPay->value, $run->entity_id);
        $data = $request->validate([
            'money_account_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'rate' => ['nullable', 'string', 'max:40'],
            'reference' => ['nullable', 'string', 'max:255'],
            'wallet_transaction_id' => ['nullable', 'integer'],
            'owed_back' => ['sometimes', 'boolean'],
            'other_address' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.line_id' => ['required', 'integer', 'distinct'],
            'items.*.paid' => ['required'],
            'items.*.settled' => ['nullable'],
        ], [], ['items.*.paid' => __('amount paid'), 'items.*.line_id' => __('person')]);
        $account = MoneyAccount::query()->whereKey($data['money_account_id'])->where('entity_id', $run->entity_id)->first();
        if ($account === null) {
            throw (new LedgerException(__('Choose an account of :entity.', ['entity' => $run->entity->code]), 'money_account_id'))->toValidation();
        }

        /** @var list<array{line_id: int, paid: mixed, settled?: mixed}> $items */
        $items = array_values($data['items']);
        $this->call(fn () => $this->payroll->pay(
            $run, $account, CarbonImmutable::parse($data['date']), $items, $request->user(),
            $data['reference'] ?? null, $data['rate'] ?? null, isset($data['wallet_transaction_id']) ? (int) $data['wallet_transaction_id'] : null,
            $request->boolean('owed_back'), $request->boolean('other_address'),
        ));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payment recorded.')]);

        return back();
    }

    /** The person paid back an overpayment (optionally matched to an incoming transfer). */
    public function refund(Request $request, PayrollPayment $payment): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPay->value, $payment->run->entity_id);
        $data = $request->validate([
            'money_account_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['nullable', 'string', 'max:40'],
            'rate' => ['nullable', 'string', 'max:40'],
            'wallet_transaction_id' => ['nullable', 'integer'],
        ]);
        $account = MoneyAccount::query()->whereKey($data['money_account_id'])->where('entity_id', $payment->run->entity_id)->first();
        if ($account === null) {
            throw (new LedgerException(__('Choose an account of :entity.', ['entity' => $payment->run->entity->code]), 'money_account_id'))->toValidation();
        }

        $this->call(fn () => $this->payroll->refund(
            $payment, $account, CarbonImmutable::parse($data['date']), $data['amount'] ?? null, $request->user(),
            $data['rate'] ?? null, isset($data['wallet_transaction_id']) ? (int) $data['wallet_transaction_id'] : null,
        ));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Refund recorded.')]);

        return back();
    }

    public function reverseRefund(Request $request, PayrollRefund $refund): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPay->value, $refund->payment->run->entity_id);
        $this->call(fn () => $this->payroll->reverseRefund($refund, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Refund reversed.')]);

        return back();
    }

    /** The account a line is planned to be paid from (payout plan). */
    public function planPayFrom(Request $request, PayrollLine $line): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPay->value, $line->run->entity_id);
        $data = $request->validate(['money_account_id' => ['nullable', 'integer']]);
        $id = $data['money_account_id'] ?? null;
        if ($id !== null && ! MoneyAccount::query()->whereKey($id)->where('entity_id', $line->run->entity_id)->whereNull('archived_at')->exists()) {
            throw ValidationException::withMessages(['money_account_id' => __('Choose an account of :entity.', ['entity' => $line->run->entity->code])]);
        }
        $line->pay_from_account_id = $id;
        $line->save();

        return back();
    }

    public function reversePayment(Request $request, PayrollPayment $payment): RedirectResponse
    {
        Gate::authorize(Permission::PayrollPay->value, $payment->run->entity_id);
        $this->call(fn () => $this->payroll->reversePayment($payment, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payment reversed.')]);

        return back();
    }

    /** Unbooked outgoing transfers of a crypto account, to match a payout. */
    public function candidates(Request $request, PayrollRun $run): JsonResponse
    {
        Gate::authorize(Permission::PayrollPay->value, $run->entity_id);
        $account = MoneyAccount::query()->whereKey($request->integer('money_account_id'))->where('entity_id', $run->entity_id)->firstOrFail();
        $addresses = $run->lines()->with('person')->get()
            ->map(fn (PayrollLine $l) => (string) ($l->payoutDetails()['crypto_address'] ?? ''))
            ->filter()->values()->all();

        $direction = $request->query('direction') === 'in' ? 'in' : 'out';

        return response()->json($this->payroll->matchCandidates($account, $direction)->map(fn (WalletTransaction $tx) => [
            'id' => $tx->id,
            'date' => $tx->occurred_at->toIso8601String(),
            // The day it is booked on (the books' time zone).
            'day' => $tx->occurred_at->copy()->setTimezone((string) config('app.timezone'))->toDateString(),
            'amount' => $this->str($tx->amount),
            'currency' => $tx->currency_code,
            'to' => $tx->to_address,
            'from' => $tx->from_address,
            'txHash' => $tx->tx_hash,
            'knownPayee' => collect($addresses)->contains(fn (string $a) => Address::equals($direction === 'in' ? $tx->from_address : $tx->to_address, $a)),
        ])->values());
    }

    /** Payslip / payment statement (PDF): payroll.view, or the person themselves once approved. */
    public function payslip(Request $request, PayrollLine $line): \Illuminate\Http\Response
    {
        $this->authorizeLineAccess($request->user(), $line);
        abort_unless($line->run->status->isPosted(), 404);
        $line->load(['run.entity', 'person', 'engagement', 'paymentItems.payment.moneyAccount']);

        $pdf = SafePdf::view('payroll.payslip', ['line' => $line, 'run' => $line->run])->output();
        $name = 'payslip-'.$line->run->label().'-'.Str::slug($line->person->displayName()).'.pdf';

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * The payroll as a PDF to share (stakeholders, accountants): totals,
     * people and payments; no payout details or internal notes.
     */
    public function report(Request $request, PayrollRun $run): \Illuminate\Http\Response
    {
        Gate::authorize(Permission::PayrollView->value, $run->entity_id);
        $run->load(['entity', 'approver:id,name', 'lines.person', 'lines.engagement', 'lines.paymentItems.payment', 'payments.moneyAccount', 'payments.items.line.person']);
        $combined = $this->combined($run);
        $rates = app(ExchangeRates::class);

        $rows = [];
        $totals = [];
        foreach ($run->lines->sortBy(fn (PayrollLine $l) => $l->person->displayName())->values() as $l) {
            $paid = $l->paymentItems->filter(fn (PayrollPaymentItem $i) => $i->payment->reversed_at === null)
                ->reduce(fn (BigDecimal $c, PayrollPaymentItem $i) => $c->plus((string) $i->settled), BigDecimal::zero());
            $net = $l->net();
            $approx = null;
            if ($combined !== null) {
                try {
                    $approx = $this->str($rates->convert($net, $l->currency_code, $combined['currency'], $combined['date']));
                } catch (MissingRateException) {
                    $approx = null;
                }
            }
            $rows[] = [
                'person' => $l->person->displayName(),
                'role' => $l->engagement->title ?? '—',
                'currency' => $l->currency_code,
                'base' => $this->str($l->base),
                'extras' => $this->str(Money::of($l->bonus)->plus((string) $l->allowance)),
                'deduction' => $this->str($l->deduction),
                'net' => $this->str($net),
                'paid' => $this->str($paid),
                'outstanding' => $this->str(BigDecimal::max($net->minus($paid), BigDecimal::zero())),
                'approx' => $approx,
            ];
            $t = $totals[$l->currency_code] ?? ['currency' => $l->currency_code, 'gross' => BigDecimal::zero(), 'deduction' => BigDecimal::zero(), 'net' => BigDecimal::zero(), 'tax' => BigDecimal::zero(), 'paid' => BigDecimal::zero(), 'outstanding' => BigDecimal::zero()];
            $t['gross'] = $t['gross']->plus($l->gross());
            $t['deduction'] = $t['deduction']->plus((string) $l->deduction);
            $t['net'] = $t['net']->plus($net);
            $t['tax'] = $t['tax']->plus((string) $l->employer_tax);
            $t['paid'] = $t['paid']->plus($paid);
            $t['outstanding'] = $t['outstanding']->plus(BigDecimal::max($net->minus($paid), BigDecimal::zero()));
            $totals[$l->currency_code] = $t;
        }
        ksort($totals);

        $pdf = SafePdf::view('payroll.report', [
            'run' => $run,
            'combined' => $combined,
            'totals' => array_values($totals),
            'rows' => $rows,
            'people' => $run->lines->pluck('person_id')->unique()->count(),
            'payments' => $run->payments->whereNull('reversed_at')->sortBy('date')->values(),
        ])->setPaper('a4', 'landscape')->output();
        $name = 'payroll-'.$run->entity->code.'-'.$run->label().'.pdf';

        activity('payroll')->causedBy($request->user())->performedOn($run)->event('exported')->log('exported');

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'"', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Contractors attach an invoice or act of work to their line. */
    public function uploadInvoice(Request $request, PayrollLine $line): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $self = PeopleAccess::isSelf($user, $line->person);
        abort_unless($self || $user->can(Permission::PayrollPrepare->value, $line->run->entity_id), 403);
        // The invoice backs the payment: it is fixed once anything was paid.
        if ($line->kind !== 'contractor' || $line->run->status === PayrollStatus::Paid || $line->paymentItems()->whereHas('payment', fn ($q) => $q->whereNull('reversed_at'))->exists()) {
            throw (new LedgerException(__('The invoice can no longer be changed.'), 'invoice'))->toValidation();
        }
        $file = $request->validate(['invoice' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']])['invoice'];

        $path = $file->storeAs("payroll/{$line->run->entity_id}/{$line->payroll_run_id}", $line->id.'-'.Str::random(12).'.'.$file->extension(), ['disk' => (string) config('filesystems.documents')]);
        // Older files are kept (the audit log records each replacement).
        $line->forceFill(['invoice_path' => $path, 'invoice_name' => mb_substr($file->getClientOriginalName(), 0, 255)])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invoice attached.')]);

        return back();
    }

    public function invoice(Request $request, PayrollLine $line): StreamedResponse
    {
        $this->authorizeLineAccess($request->user(), $line);
        abort_if($line->invoice_path === null, 404);

        return Storage::disk((string) config('filesystems.documents'))->download($line->invoice_path, $line->invoice_name ?? 'invoice', ['X-Content-Type-Options' => 'nosniff']);
    }

    private function authorizeLineAccess(User $user, PayrollLine $line): void
    {
        abort_unless($user->can(Permission::PayrollView->value, $line->run->entity_id) || PeopleAccess::isSelf($user, $line->person), 403);
    }

    /** @return array<string, mixed> */
    private function line(PayrollLine $l, bool $withPayout): array
    {
        $settled = $l->paymentItems->filter(fn (PayrollPaymentItem $i) => $i->payment->reversed_at === null)
            ->reduce(fn (BigDecimal $c, PayrollPaymentItem $i) => $c->plus($i->settled), BigDecimal::zero());

        return [
            'id' => $l->id,
            // The details approved with the run (PayrollLine::payoutDetails).
            'person' => ['id' => $l->person->id, 'name' => $l->person->displayName(), 'cryptoAddress' => $withPayout ? ($l->payoutDetails()['crypto_address'] ?? null) : null, 'cryptoNetwork' => $withPayout ? ($l->payoutDetails()['crypto_network'] ?? null) : null, 'iban' => $withPayout ? ($l->payoutDetails()['iban'] ?? null) : null],
            'engagement' => $l->engagement?->title,
            'kind' => $l->kind,
            'currency' => $l->currency_code,
            'computedBase' => $this->str($l->computed_base),
            'base' => $this->str($l->base),
            'baseOverridden' => $l->base_overridden,
            'skipped' => $l->skipped,
            'bonus' => $this->str($l->bonus),
            'allowance' => $this->str($l->allowance),
            'deduction' => $this->str($l->deduction),
            'employerTax' => $this->str($l->employer_tax),
            'gross' => $this->str($l->gross()),
            'net' => $this->str($l->net()),
            'settled' => $this->str($settled),
            'remaining' => $this->str($l->net()->minus($settled)),
            'payoutMethod' => $l->payout_method,
            'note' => $l->note,
            'calculation' => $l->calculation,
            'hasInvoice' => $l->invoice_path !== null,
            'invoiceName' => $l->invoice_name,
        ];
    }

    /**
     * Net and employer cost per currency.
     *
     * @param  iterable<PayrollLine>  $lines
     * @return list<array{currency: string, gross: string, net: string, employerTax: string}>
     */
    private function totals(iterable $lines): array
    {
        $by = [];
        foreach ($lines as $l) {
            $by[$l->currency_code] ??= ['gross' => BigDecimal::zero(), 'net' => BigDecimal::zero(), 'tax' => BigDecimal::zero()];
            $by[$l->currency_code]['gross'] = $by[$l->currency_code]['gross']->plus($l->gross());
            $by[$l->currency_code]['net'] = $by[$l->currency_code]['net']->plus($l->net());
            $by[$l->currency_code]['tax'] = $by[$l->currency_code]['tax']->plus($l->employer_tax);
        }
        ksort($by);

        return array_map(fn (string $c, array $t) => ['currency' => $c, 'gross' => $this->str($t['gross']), 'net' => $this->str($t['net']), 'employerTax' => $this->str($t['tax'])], array_keys($by), $by);
    }

    /**
     * The whole payroll in the reporting currency, at the rates of the
     * period end (today while the month runs). Currencies without a rate are
     * listed instead of guessed.
     *
     * @return array{currency: string, net: string, gross: string, date: string, missing: list<string>}|null
     */
    private function combined(PayrollRun $run): ?array
    {
        $totals = $this->totals($run->lines);
        if ($totals === []) {
            return null;
        }
        $currency = Settings::reportingCurrency();
        $date = $run->periodEnd()->min(CarbonImmutable::today());
        $rates = app(ExchangeRates::class);
        $net = BigDecimal::zero();
        $gross = BigDecimal::zero();
        $missing = [];
        foreach ($totals as $t) {
            try {
                $net = $net->plus($rates->convert(BigDecimal::of($t['net']), $t['currency'], $currency, $date));
                $gross = $gross->plus($rates->convert(BigDecimal::of($t['gross']), $t['currency'], $currency, $date));
            } catch (MissingRateException) {
                $missing[] = $t['currency'];
            }
        }

        return ['currency' => $currency, 'net' => $this->str($net), 'gross' => $this->str($gross), 'date' => $date->toDateString(), 'missing' => $missing];
    }

    /**
     * How far paying is: people whose every line is settled, of those owed
     * anything, and overpayments still to be paid back.
     *
     * @return array{paid: int, total: int, owedBack: bool}
     */
    private function progress(PayrollRun $run): array
    {
        $owed = $run->lines->filter(fn (PayrollLine $l) => $l->net()->isPositive());
        $settled = fn (PayrollLine $l) => $l->paymentItems->filter(fn (PayrollPaymentItem $i) => $i->payment->reversed_at === null)
            ->reduce(fn (BigDecimal $c, PayrollPaymentItem $i) => $c->plus((string) $i->settled), BigDecimal::zero());
        $people = $owed->groupBy('person_id');

        return [
            'paid' => $people->filter(fn ($lines) => $lines->every(fn (PayrollLine $l) => ! $l->net()->isGreaterThan($settled($l))))->count(),
            'total' => $people->count(),
            'owedBack' => $run->payments->contains(fn (PayrollPayment $p) => $p->overpaid !== null && $p->reversed_at === null
                && BigDecimal::of($p->overpaid)->isGreaterThan($p->refunds->whereNull('reversed_at')->reduce(fn (BigDecimal $c, PayrollRefund $r) => $c->plus((string) $r->amount), BigDecimal::zero()))),
        ];
    }

    private function str(BigDecimal|string|null $v): string
    {
        return (string) Money::of($v ?? '0')->strippedOfTrailingZeros();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call();
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
    }
}
