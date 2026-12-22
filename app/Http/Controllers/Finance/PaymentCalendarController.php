<?php

namespace App\Http\Controllers\Finance;

use App\Commitments\ExpectedPayments;
use App\Commitments\PaymentCalendar;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Models\ExpectedPayment;
use App\Models\User;
use App\Support\CurrentEntity;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $current = CurrentEntity::get($request);

        return Inertia::render('finance/payments', [
            ...$calendar->build($user, $current !== null && $user->can(Permission::FinanceView->value, $current) ? $current->id : null),
            // Someone who only looks after a commitment can't open the list.
            'canOpenCommitments' => $user->access()->canAnywhere(Permission::FinanceView),
        ]);
    }

    public function paid(Request $request, ExpectedPayment $payment, ExpectedPayments $payments): RedirectResponse
    {
        $user = $this->resolver($request, $payment);
        $data = $request->validate(['paid_on' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:500']], [], ['paid_on' => __('payment date')]);

        return $this->answer(fn () => $payments->markPaid($user, $payment, CarbonImmutable::parse($data['paid_on']), $data['note'] ?? null), __('Marked as paid.'));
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
