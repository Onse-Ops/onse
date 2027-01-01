<?php

namespace App\Http\Controllers;

use App\Compliance\ComplianceAccess;
use App\Compliance\ComplianceRequests;
use App\Enums\PayrollStatus;
use App\Equity\Vesting;
use App\Http\Controllers\People\PersonDocumentController;
use App\Ledger\Rules\RuleSubmissions;
use App\Models\AgreementSigner;
use App\Models\EquityGrant;
use App\Models\PayrollLine;
use App\Models\Person;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Notifications\PayoutDetailsChanged;
use App\Payroll\PaymentMethods;
use App\People\PayoutNetworks;
use App\People\PersonEngagementData;
use App\People\ProfileCompleteness;
use App\People\Signing;
use App\People\TimeOff\PeopleCalendar;
use App\Support\IsoCodes;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
            'recordings' => app(RuleSubmissions::class)->for($user),
            'payslips' => $person && Modules::on(Module::Payroll) ? $this->payslips($person) : null,
            'grants' => $person && Modules::on(Module::Equity) ? EquityGrant::query()->with(['plan.entity:id,code', 'events'])->where('person_id', $person->id)->get()
                ->map(fn (EquityGrant $g) => [
                    'id' => $g->id, 'entity' => $g->plan->entity->code, 'plan' => $g->plan->name, 'type' => $g->type, 'quantity' => $g->quantity,
                    ...app(Vesting::class)->summary($g, CarbonImmutable::today()),
                ])->values() : [],
            'profile' => $person ? ProfileCompleteness::for($person) : null,
            'activity' => ActivityController::recent($user, limit: 8, mine: true),
            'toSign' => Modules::on(Module::Agreements) ? $this->toSign($user) : [],
            'payoutOptions' => $person && Modules::on(Module::Employment) ? app(PaymentMethods::class)->forPerson($person) : null,
            // The next two weeks on the people calendar.
            'comingUp' => PeopleCalendar::canOpen($user) ? app(PeopleCalendar::class)->items($user, CarbonImmutable::today(), CarbonImmutable::today()->addDays(13)) : [],
            'toDecide' => app(PeopleCalendar::class)->toDecide($user),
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

    /**
     * Documents waiting for this user's signature, whose turn it is.
     *
     * @return list<array<string, mixed>>
     */
    private function toSign(User $user): array
    {
        $personId = $user->person?->id;

        return array_values(AgreementSigner::query()->with('agreement.entity')
            ->where(fn ($q) => $q->where('user_id', $user->id)->when($personId, fn ($w) => $w->orWhere(fn ($p) => $p->whereNull('user_id')->where('person_id', $personId))))
            ->where('status', 'pending')->whereNotNull('token_hash')
            ->whereHas('agreement', fn ($q) => $q->whereIn('status', ['sent', 'partially_signed']))
            ->get()
            ->map(fn (AgreementSigner $s) => [
                'id' => $s->id,
                'title' => $s->agreement->title,
                'entity' => $s->agreement->entity->legal_name ?? $s->agreement->entity->name,
                'role' => $s->role,
            ])->all());
    }

    /** Open a document for signing straight from the portal. */
    public function sign(Request $request, AgreementSigner $signer, Signing $signing): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $signer->loadMissing('agreement');
        $token = $signing->portalLink($signer, $user);
        if ($token === null) {
            abort_unless(Signing::isSigner($user, $signer), 403);
            Inertia::flash('toast', ['type' => 'error', 'message' => __('This document is no longer waiting for your signature.')]);

            return to_route('portal');
        }

        return redirect()->route('sign.show', $token);
    }

    /** Step-by-step profile wizard: the person fills in their own details. */
    public function profile(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $person = $user->person;
        // The portal explains that the login is not linked to a person yet.
        if ($person === null) {
            return to_route('portal');
        }

        $steps = ['personal', 'tax', 'documents', ...(Modules::on(Module::Employment) ? ['payout'] : []), 'review'];

        return Inertia::render('portal/profile', [
            'person' => [
                'id' => $person->id,
                'legal_name' => $person->legal_name,
                'preferred_name' => $person->preferred_name,
                'email' => $person->email,
                'phone' => $person->phone,
                'date_of_birth' => $person->date_of_birth,
                'share_birthday' => $person->share_birthday,
                'emergency_contact' => $person->emergency_contact,
                'citizenship' => $person->citizenship,
                'tax_residency' => $person->tax_residency,
                'tax_id' => $person->tax_id,
                'address' => $person->address,
            ],
            'payout' => [
                'current' => $person->payout_details,
                'pending' => $person->payout_pending,
            ],
            'payoutOptions' => app(PaymentMethods::class)->forPerson($person),
            'documents' => PersonDocumentController::rows($user, $person),
            'documentTypes' => ComplianceAccess::uploadableTypes($user, $person),
            // Companies that asked for documents (Compliance tab → Request documents).
            'requested' => app(ComplianceRequests::class)->openFor($person),
            'countries' => IsoCodes::countries(),
            'profile' => ProfileCompleteness::for($person),
            'steps' => $steps,
            'step' => in_array($request->query('step'), $steps, true) ? $request->query('step') : 'personal',
        ]);
    }

    /** Saves one wizard step: only the fields that step sends are touched. */
    public function updateProfile(Request $request): RedirectResponse
    {
        /** @var Person|null $person */
        $person = $request->user()->person;
        abort_if($person === null, 404);

        foreach (['citizenship', 'tax_residency'] as $country) {
            if ($request->has($country)) {
                $request->merge([$country => $request->filled($country) ? mb_strtoupper(trim((string) $request->input($country))) : null]);
            }
        }

        $data = $request->validate([
            'legal_name' => ['sometimes', 'required', 'string', 'max:255'],
            'preferred_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:64'],
            'date_of_birth' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before:today'],
            'emergency_contact' => ['sometimes', 'nullable', 'string', 'max:500'],
            'citizenship' => ['sometimes', 'nullable', Rule::in(IsoCodes::countries())],
            'tax_residency' => ['sometimes', 'nullable', Rule::in(IsoCodes::countries())],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'share_birthday' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('share_birthday', $data)) {
            $person->share_birthday = (bool) $data['share_birthday'];
            unset($data['share_birthday']);
        }
        $person->fill(array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $data));
        if ($person->isDirty()) {
            $person->save();
            activity('people')->causedBy($request->user())->performedOn($person)->event('profile_self_updated')
                ->withProperties(['fields' => array_keys($person->getChanges())])->log('profile_self_updated');
        }

        return back();
    }

    /** The person confirms the wizard is done (HR sees when). */
    public function completeProfile(Request $request): RedirectResponse
    {
        /** @var Person|null $person */
        $person = $request->user()->person;
        abort_if($person === null, 404);

        $person->forceFill(['profile_completed_at' => now()])->save();
        activity('people')->causedBy($request->user())->performedOn($person)->event('profile_completed')->log('profile_completed');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Thank you! Your profile is saved.')]);

        return to_route('portal');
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
            // Only networks a company they work for can pay on.
            'crypto_network' => ['nullable', 'required_with:crypto_address', Rule::in(app(PaymentMethods::class)->forPerson($person)['networks'])],
        ]);
        if (filled($data['crypto_address'] ?? null)) {
            $address = PayoutNetworks::normalize((string) $data['crypto_network'], (string) $data['crypto_address']);
            if ($address === null) {
                throw ValidationException::withMessages(['crypto_address' => __('This is not a :network address.', ['network' => config("crypto.chains.{$data['crypto_network']}.name")])]);
            }
            $data['crypto_address'] = $address;
        } elseif (array_key_exists('crypto_address', $data) || array_key_exists('crypto_network', $data)) {
            $data['crypto_network'] = null;
        }

        // The form sends only the ways a company can pay now; the rest of the
        // details (e.g. an address for a network no longer used) stay.
        $person->payout_pending = [
            ...($person->payout_pending ?? $person->payout_details ?? []),
            ...array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data),
        ];
        $person->payout_pending_at = now();
        $person->sealPayout();
        $person->save();

        activity('people')->causedBy($request->user())->performedOn($person)->event('payout_requested')->log('payout_requested');
        PayoutDetailsChanged::send($person, 'requested', $person->payout_pending);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sent for approval. HR will confirm the change.')]);

        return back();
    }
}
