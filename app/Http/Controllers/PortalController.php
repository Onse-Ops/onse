<?php

namespace App\Http\Controllers;

use App\Enums\PayrollStatus;
use App\Equity\Vesting;
use App\Models\AgreementSigner;
use App\Models\EquityGrant;
use App\Models\PayrollLine;
use App\Models\Person;
use App\Models\User;
use App\People\PersonEngagementData;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The employee portal: what the signed-in person can see about themselves.
 */
class PortalController extends Controller
{
    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $person = $user->person;

        return Inertia::render('portal/index', [
            'person' => $person ? [
                'id' => $person->id,
                'name' => $person->displayName(),
                'legalName' => $person->legal_name,
                'email' => $person->email,
                'phone' => $person->phone,
            ] : null,
            ...($person ? app(PersonEngagementData::class)->forShow($user, $person) : []),
            'payslips' => $person ? $this->payslips($person) : [],
            'grants' => $person ? EquityGrant::query()->with(['plan.entity:id,code', 'events'])->where('person_id', $person->id)->get()
                ->map(fn (EquityGrant $g) => [
                    'id' => $g->id, 'entity' => $g->plan->entity->code, 'plan' => $g->plan->name, 'type' => $g->type, 'quantity' => $g->quantity,
                    ...app(Vesting::class)->summary($g, CarbonImmutable::today()),
                ])->values() : [],
            'pendingSignatures' => $person ? AgreementSigner::query()->where('person_id', $person->id)->where('status', 'pending')
                ->whereHas('agreement', fn ($q) => $q->whereIn('status', ['sent', 'partially_signed']))->count() : 0,
        ]);
    }

    /**
     * Own payroll lines of approved runs.
     *
     * @return array<int, array<string, mixed>>
     */
    private function payslips(Person $person): array
    {
        return PayrollLine::query()->with(['run.entity:id,code', 'paymentItems.payment'])->where('person_id', $person->id)
            ->whereHas('run', fn ($q) => $q->whereIn('status', [PayrollStatus::Approved->value, PayrollStatus::Paid->value]))
            ->get()->sortByDesc(fn (PayrollLine $l) => $l->run->period)
            ->map(function (PayrollLine $l) {
                $settled = $l->paymentItems->filter(fn ($i) => $i->payment->reversed_at === null)
                    ->reduce(fn (BigDecimal $c, $i) => $c->plus((string) $i->settled), BigDecimal::zero());

                return [
                    'id' => $l->id,
                    'period' => $l->run->label(),
                    'entity' => $l->run->entity->code,
                    'currency' => $l->currency_code,
                    'net' => (string) $l->net()->strippedOfTrailingZeros(),
                    'paid' => (string) $settled->strippedOfTrailingZeros(),
                    'kind' => $l->kind,
                    'hasInvoice' => $l->invoice_path !== null,
                    'canUploadInvoice' => $l->kind === 'contractor' && $settled->isZero(),
                ];
            })->values()->all();
    }

    /** The person proposes new payout details; HR approves them. */
    public function updatePayout(Request $request): RedirectResponse
    {
        /** @var Person|null $person */
        $person = $request->user()->person;
        abort_if($person === null, 404);

        $data = $request->validate([
            'iban' => ['nullable', 'string', 'max:64', 'regex:/^[A-Z]{2}[0-9A-Z ]{10,40}$/i'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'crypto_address' => ['nullable', 'string', 'max:100'],
            'crypto_network' => ['nullable', 'string', 'max:32'],
        ]);

        $person->payout_pending = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data);
        $person->payout_pending_at = now();
        $person->save();

        activity('people')->causedBy($request->user())->performedOn($person)->event('payout_requested')->log('payout_requested');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sent for approval. HR will confirm the change.')]);

        return back();
    }
}
