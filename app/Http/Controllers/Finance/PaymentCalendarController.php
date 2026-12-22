<?php

namespace App\Http\Controllers\Finance;

use App\Commitments\ExpectedPayments;
use App\Commitments\PaymentCalendar;
use App\Commitments\PaymentLine;
use App\Commitments\PaymentMatcher;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Models\ExpectedPayment;
use App\Models\User;
use App\Support\CurrentEntity;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** What should be paid or come in, when, and whether it was. */
class PaymentCalendarController extends Controller
{
    public function index(Request $request, PaymentCalendar $calendar): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PaymentCalendar::canOpen($user), 403);
        // An email's link opens its payment, whatever company is being viewed.
        $open = $request->integer('payment') ?: null;
        $current = $open === null ? CurrentEntity::get($request) : null;

        return Inertia::render('finance/payments', [
            'open' => $open,
            ...$calendar->build($user, $current !== null && $user->can(Permission::FinanceView->value, $current) ? $current->id : null),
            // Someone who only looks after a commitment can't open the list.
            'canOpenCommitments' => $user->access()->canAnywhere(Permission::FinanceView),
        ]);
    }

    /** Inbox → Payments: only what waits for this person's answer. */
    public function waiting(Request $request, PaymentCalendar $calendar): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PaymentCalendar::canOpen($user), 403);
        $page = $calendar->build($user);

        return Inertia::render('finance/payments-waiting', [
            'today' => $page['today'],
            'payments' => array_values(array_filter($page['attention'], fn (array $r) => $r['id'] !== null && $r['canResolve'])),
        ]);
    }

    public function paid(Request $request, ExpectedPayment $payment, ExpectedPayments $payments): RedirectResponse
    {
        $user = $this->resolver($request, $payment);
        $data = $request->validate(['paid_on' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:500'],
            // Also record the transaction, for this much in the account's currency.
            'record_amount' => ['nullable', 'string', 'max:40']], [], ['paid_on' => __('payment date')]);

        return $this->answer(fn () => $payments->markPaid($user, $payment, CarbonImmutable::parse($data['paid_on']), $data['note'] ?? null, $data['record_amount'] ?? null),
            filled($data['record_amount'] ?? null) ? __('Paid and recorded.') : __('Marked as paid.'));
    }

    /** "It's this one": a suggested bank line or transfer. */
    public function match(Request $request, ExpectedPayment $payment, ExpectedPayments $payments, PaymentMatcher $matcher): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Statement lines are finance's, not every responsible person's.
        Gate::authorize(Permission::FinancePost->value, $payment->commitment->entity_id);
        $data = $request->validate(['kind' => ['required', Rule::in([PaymentLine::BANK, PaymentLine::WALLET])], 'id' => ['required', 'integer']]);

        return $this->answer(function () use ($user, $payment, $payments, $matcher, $data) {
            $line = $matcher->candidate($payment, $data['kind'], (int) $data['id']);
            if ($line === null) {
                throw new LedgerException(__('That line no longer fits this payment.'), 'payment');
            }
            $payments->matchLine($user, $payment, $line);
        }, __('Matched.'));
    }

    public function skip(Request $request, ExpectedPayment $payment, ExpectedPayments $payments): RedirectResponse
    {
        $user = $this->resolver($request, $payment);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        return $this->answer(fn () => $payments->skip($user, $payment, $note), __('Payment skipped.'));
    }

    public function reopen(Request $request, ExpectedPayment $payment, ExpectedPayments $payments): RedirectResponse
    {
        $user = $this->resolver($request, $payment);

        return $this->answer(fn () => $payments->reopen($user, $payment), __('Payment is open again.'));
    }

    private function resolver(Request $request, ExpectedPayment $payment): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ExpectedPayments::canResolve($user, $payment->commitment), 403);

        return $user;
    }

    private function answer(\Closure $act, string $message): RedirectResponse
    {
        try {
            $act();
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
