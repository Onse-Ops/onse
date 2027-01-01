<?php

namespace App\Http\Controllers\People;

use App\Documents\DocumentTypes;
use App\Enums\AgreementStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Models\Agreement;
use App\Models\AgreementSigner;
use App\Models\AgreementTemplate;
use App\Models\Compensation;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\SignatureEvent;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\AgreementDocuments;
use App\People\AgreementRenderer;
use App\People\PeopleAccess;
use App\People\SignaturePlacements;
use App\People\Signing;
use App\Support\CurrentEntity;
use App\Support\Pdf\PdfStamper;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgreementController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::AgreementsManage), 403);

        $ids = $user->access()->entityIdsWith(Permission::AgreementsManage);
        $current = CurrentEntity::get($request);
        $status = AgreementStatus::tryFrom((string) $request->query('status'));

        return Inertia::render('people/agreements/index', [
            'agreements' => Agreement::query()->with(['person:id,legal_name,preferred_name', 'counterparty:id,name', 'entity:id,code', 'signers'])
                ->when($ids !== null, fn ($q) => $q->whereIn('entity_id', $ids))
                ->when($current && $user->can(Permission::AgreementsManage->value, $current), fn ($q) => $q->where('entity_id', $current->id))
                ->when($status, fn ($q, $s) => $q->where('status', $s))
                ->orderByDesc('updated_at')
                ->paginate(30)->withQueryString()
                ->through(fn (Agreement $a) => [
                    'id' => $a->id,
                    'title' => $a->title,
                    'type' => DocumentTypes::label($a->type),
                    ...self::party($a),
                    'entity' => $a->entity->code,
                    'status' => $a->status->value,
                    'statusLabel' => self::statusLabel($a),
                    'signed' => $a->signers->where('status', 'signed')->count(),
                    'signers' => $a->signers->count(),
                    'expiryDate' => $a->expiry_date?->toDateString(),
                ]),
            'filters' => ['status' => $status?->value],
            'statuses' => array_map(fn (AgreementStatus $s) => ['value' => $s->value, 'label' => $s->label()], AgreementStatus::cases()),
            'canManageTemplates' => $user->access()->canAnywhere(Permission::AgreementsManage),
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::AgreementsManage), 403);
        $person = Person::query()->whereKey($request->integer('person'))->first();
        if ($person !== null && ! PeopleAccess::can($user, $person, Permission::PeopleView)) {
            $person = null;
        }
        // ?counterparty=ID: a contract with a vendor or customer (from its page).
        $counterparty = $person === null && $request->filled('counterparty')
            ? Counterparty::query()->active()->whereKey($request->integer('counterparty'))->first()
            : null;

        return Inertia::render('people/agreements/form', [
            'agreement' => null,
            'person' => $person ? self::personProps($person) : null,
            'counterparty' => $counterparty ? self::counterpartyProps($counterparty) : null,
            ...$this->formOptions($user, $person),
        ]);
    }

    public function store(Request $request, AgreementDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validated($request);
        $person = filled($data['person_id'] ?? null) ? Person::query()->whereKey($data['person_id'])->firstOrFail() : null;

        $agreement = DB::transaction(function () use ($data, $request, $documents, $user, $person) {
            $agreement = Agreement::query()->create([...$this->attributes($data), 'created_by' => $user->id]);
            // Signers first: the template may name the company signatory.
            $this->syncSigners($agreement, $data['signers'] ?? [], $person);
            $this->applyDocument($agreement, $data, $request, $documents);

            return $agreement;
        });

        activity('people')->causedBy($user)->performedOn($agreement)->event('agreement_created')->log('agreement_created');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Agreement saved as a draft.')]);

        return to_route('people.agreements.show', $agreement);
    }

    public function show(Request $request, Agreement $agreement): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canManage = $user->can(Permission::AgreementsManage->value, $agreement->entity_id);
        abort_unless($canManage || $this->isOwnSentAgreement($user, $agreement), 403);

        $agreement->load(['person', 'counterparty', 'entity', 'engagement', 'signers', 'events.signer', 'creator:id,name', 'recorder:id,name']);

        return Inertia::render('people/agreements/show', [
            'agreement' => [
                'id' => $agreement->id,
                'title' => $agreement->title,
                'type' => $agreement->type,
                'typeLabel' => DocumentTypes::label($agreement->type),
                'status' => $agreement->status->value,
                'statusLabel' => self::statusLabel($agreement),
                ...self::party($agreement),
                'entity' => ['id' => $agreement->entity->id, 'code' => $agreement->entity->code, 'name' => $agreement->entity->name],
                'signedOn' => $agreement->signed_on?->toDateString(),
                'recordedBy' => $agreement->recorder?->name,
                'engagement' => $agreement->engagement?->title,
                'effectiveDate' => $agreement->effective_date?->toDateString(),
                'expiryDate' => $agreement->expiry_date?->toDateString(),
                'autoRenew' => $agreement->auto_renew,
                'sequential' => $agreement->sequential,
                'generated' => $agreement->isGenerated(),
                'hasDocument' => $agreement->document_path !== null,
                'placements' => count($agreement->placements ?? []),
                'stamped' => $agreement->stamped,
                'documentSha256' => $agreement->document_sha256,
                'signedSha256' => $agreement->signed_sha256,
                'hasSigned' => $agreement->signed_path !== null,
                'voidReason' => $agreement->void_reason,
                'createdBy' => $agreement->creator?->name,
                'sentAt' => $agreement->sent_at?->toIso8601String(),
                'completedAt' => $agreement->completed_at?->toIso8601String(),
                'signers' => $agreement->signers->map(fn (AgreementSigner $s) => [
                    'id' => $s->id,
                    'position' => $s->position,
                    'role' => $s->role,
                    'name' => $s->name,
                    'email' => $s->email,
                    'status' => $s->status,
                    'viewedAt' => $s->viewed_at?->toIso8601String(),
                    'signedAt' => $s->signed_at?->toIso8601String(),
                    'signatureType' => $s->signature_type,
                    'declinedReason' => $s->declined_reason,
                    'signedOutside' => $s->signed_outside,
                    // The viewer is this signer: they can sign right here.
                    'isMe' => Signing::isSigner($user, $s),
                ])->values(),
                'events' => $canManage ? $agreement->events->map(fn (SignatureEvent $e) => [
                    'id' => $e->id,
                    'event' => $e->event,
                    'signer' => $e->signer?->name,
                    'ip' => $e->ip,
                    'at' => $e->created_at->toIso8601String(),
                ])->values() : [],
            ],
            'canManage' => $canManage,
            // Signature boxes go on uploaded PDFs, where qpdf can stamp them.
            'canPlace' => $canManage && $agreement->status === AgreementStatus::Draft && ! $agreement->isGenerated()
                && $agreement->document_path !== null && app(PdfStamper::class)->available(),
        ]);
    }

    /** Place signature boxes on an uploaded draft PDF. */
    public function placements(Request $request, Agreement $agreement, AgreementDocuments $documents, PdfStamper $stamper): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeDraft($user, $agreement);
        abort_if($agreement->isGenerated() || $agreement->document_path === null, 404);

        $pdf = (string) $documents->disk($agreement)->get($agreement->document_path);

        return Inertia::render('people/agreements/placements', [
            'agreement' => ['id' => $agreement->id, 'title' => $agreement->title],
            'documentUrl' => route('people.agreements.download', $agreement),
            'signers' => $agreement->signers()->get()->map(fn (AgreementSigner $s) => [
                'position' => $s->position, 'name' => $s->name, 'role' => $s->role, 'signedOutside' => $s->signed_outside,
            ])->values(),
            'placements' => $agreement->placements ?? [],
            'available' => $stamper->available(),
            // Stamping makes a copy; their digital signature stays valid on the original only.
            'digitallySigned' => $stamper->hasDigitalSignature($pdf),
        ]);
    }

    public function savePlacements(Request $request, Agreement $agreement, AgreementDocuments $documents, SignaturePlacements $placements): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeDraft($user, $agreement);
        abort_if($agreement->isGenerated() || $agreement->document_path === null, 404);

        $input = $request->validate(['placements' => ['present', 'array'], 'placements.*' => ['array']])['placements'];
        $pdf = (string) $documents->disk($agreement)->get($agreement->document_path);
        $agreement->forceFill(['placements' => $placements->validated($agreement, array_values($input), $pdf) ?: null])->save();
        activity('people')->causedBy($user)->performedOn($agreement)->event('placements_saved')->withProperties(['boxes' => count($agreement->placements ?? [])])->log('placements_saved');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Signature boxes saved.')]);

        return to_route('people.agreements.show', $agreement);
    }

    public function edit(Request $request, Agreement $agreement, AgreementRenderer $renderer): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeDraft($user, $agreement);
        $agreement->load('signers', 'person', 'counterparty');
        // The text may hold pay or personal details filled by someone with
        // more rights: this viewer gets it masked and cannot change it.
        $withheld = AgreementRenderer::withheldFor($user, $agreement);
        $body = $agreement->body_html;
        $bodyLocked = $body !== null && $renderer->revealed($body, $agreement, $withheld) !== [];

        return Inertia::render('people/agreements/form', [
            'agreement' => [
                'id' => $agreement->id,
                'entityId' => $agreement->entity_id,
                'personId' => $agreement->person_id,
                'counterpartyId' => $agreement->counterparty_id,
                'engagementId' => $agreement->engagement_id,
                'compensationId' => $agreement->compensation_id,
                'templateId' => $agreement->template_id,
                'type' => $agreement->type,
                'title' => $agreement->title,
                'effectiveDate' => $agreement->effective_date?->toDateString(),
                'expiryDate' => $agreement->expiry_date?->toDateString(),
                'autoRenew' => $agreement->auto_renew,
                'sequential' => $agreement->sequential,
                'fields' => (object) ($agreement->fields ?? []),
                'bodyHtml' => $body !== null && $bodyLocked ? $renderer->mask($body, $agreement, $withheld) : $body,
                'bodyLocked' => $bodyLocked,
                'hasUpload' => ! $agreement->isGenerated() && $agreement->document_path !== null,
                'signers' => $agreement->signers->map(fn (AgreementSigner $s) => ['role' => $s->role, 'person_id' => $s->person_id, 'name' => $s->name, 'email' => $s->email, 'signed_outside' => $s->signed_outside])->values(),
            ],
            'person' => $agreement->person ? self::personProps($agreement->person) : null,
            'counterparty' => $agreement->counterparty ? self::counterpartyProps($agreement->counterparty) : null,
            ...$this->formOptions($user, $agreement->person, $agreement->entity_id, $agreement->type),
        ]);
    }

    public function update(Request $request, Agreement $agreement, AgreementDocuments $documents, AgreementRenderer $renderer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeDraft($user, $agreement);
        $data = $this->validated($request, $agreement);
        if (! $user->can(Permission::CompensationView->value, $agreement->entity_id)) {
            // Someone who cannot see pay cannot choose it either: the pay
            // picked by someone who can stays (for the same engagement).
            $data['compensation_id'] = (int) ($data['engagement_id'] ?? 0) === $agreement->engagement_id ? $agreement->compensation_id : null;
        }
        if ($this->bodyHiddenFrom($user, $agreement, $renderer)) {
            // The text holds details this user cannot see: it stays as it is
            // (a new upload still replaces it), and so do the records it was filled from.
            unset($data['body_html']);
            $data = [...$data, 'template_id' => $agreement->template_id, 'person_id' => $agreement->person_id, 'counterparty_id' => $agreement->counterparty_id, 'engagement_id' => $agreement->engagement_id, 'compensation_id' => $agreement->compensation_id, 'keep_body' => true];
        }

        $this->assertTextMatchesLinks($agreement, $data, $request, $renderer);

        DB::transaction(function () use ($agreement, $data, $request, $documents) {
            $agreement->update($this->attributes($data));
            $agreement->load('person');
            $this->syncSigners($agreement, $data['signers'] ?? [], $agreement->person);
            $this->applyDocument($agreement, $data, $request, $documents);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Agreement saved.')]);

        return to_route('people.agreements.show', $agreement);
    }

    public function send(Request $request, Agreement $agreement, Signing $signing): RedirectResponse
    {
        $this->authorizeDraft($request->user(), $agreement);

        /** @var User $user */
        $user = $request->user();
        try {
            $agreement = $signing->send($agreement, $user);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        // Only the sender was asked (a form only we sign): straight to signing.
        $invited = $agreement->signers()->where('status', 'pending')->get();
        if ($invited->every(fn (AgreementSigner $s) => Signing::isSigner($user, $s)) && ($token = $this->signNowToken($agreement, $user, $signing))) {
            return redirect()->route('sign.show', $token);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sent for signature.')]);

        return back();
    }

    /** Sign an open agreement as the signed-in signer whose turn it is, without the emailed code. */
    public function signNow(Request $request, Agreement $agreement, Signing $signing): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Whoever may open the agreement: HR, or the person on their own (the page offers them the button too).
        abort_unless($user->can(Permission::AgreementsManage->value, $agreement->entity_id) || $this->isOwnSentAgreement($user, $agreement), 403);

        if ($token = $this->signNowToken($agreement, $user, $signing)) {
            return redirect()->route('sign.show', $token);
        }
        Inertia::flash('toast', ['type' => 'error', 'message' => __('This document is no longer waiting for your signature.')]);

        return back();
    }

    private function signNowToken(Agreement $agreement, User $user, Signing $signing): ?string
    {
        $signer = $agreement->signers()->where('status', 'pending')->get()
            ->first(fn (AgreementSigner $s) => Signing::isSigner($user, $s));
        if ($signer === null) {
            return null;
        }
        $signer->setRelation('agreement', $agreement);

        return $signing->portalLink($signer, $user);
    }

    /** Record a draft whose uploaded PDF was already signed outside Onse. */
    public function record(Request $request, Agreement $agreement, Signing $signing): RedirectResponse
    {
        $this->authorizeDraft($request->user(), $agreement);
        $data = $request->validate([
            'signed_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'ask_person' => ['required', 'boolean'],
        ]);

        try {
            $agreement = $signing->record($agreement, $request->user(), CarbonImmutable::parse($data['signed_on']), (bool) $data['ask_person']);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $agreement->status === AgreementStatus::Signed
            ? __('Recorded as signed.')
            : __('Recorded. :name is asked to confirm it.', ['name' => $agreement->partyName()])]);

        return back();
    }

    public function void(Request $request, Agreement $agreement, Signing $signing): RedirectResponse
    {
        Gate::authorize(Permission::AgreementsManage->value, $agreement->entity_id);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        try {
            $signing->void($agreement, $reason, $request->user());
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        return back();
    }

    public function remind(Request $request, Agreement $agreement, AgreementSigner $signer, Signing $signing): RedirectResponse
    {
        Gate::authorize(Permission::AgreementsManage->value, $agreement->entity_id);
        abort_unless($signer->agreement_id === $agreement->id, 404);

        $sent = $signing->remind($signer);
        Inertia::flash('toast', $sent
            ? ['type' => 'success', 'message' => __('Reminder sent.')]
            : ['type' => 'info', 'message' => __('Nothing was sent: this signer has nothing to sign right now.')]);

        return back();
    }

    public function destroy(Request $request, Agreement $agreement): RedirectResponse
    {
        $this->authorizeDraft($request->user(), $agreement);

        DB::transaction(function () use ($agreement) {
            if ($agreement->document_path) {
                app(AgreementDocuments::class)->disk($agreement)->delete($agreement->document_path);
            }
            $agreement->delete();
        });

        return to_route('people.agreements.index');
    }

    /** The document (or, with ?signed=1, the signed PDF / certificate). */
    public function download(Request $request, Agreement $agreement, AgreementDocuments $documents): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $own = $this->isOwnSentAgreement($user, $agreement);
        abort_unless($user->can(Permission::AgreementsManage->value, $agreement->entity_id) || $own, 403);
        // A generated PDF carries the filled text: not for someone who may not see its pay or personal details.
        abort_if(! $own && $agreement->isGenerated() && $this->bodyHiddenFrom($user, $agreement, app(AgreementRenderer::class)), 403, __('This document contains pay or personal details you are not allowed to see.'));

        $signed = $request->boolean('signed');
        $path = $signed ? $agreement->signed_path : $agreement->document_path;
        abort_if($path === null, 404);

        $name = str($agreement->title)->slug()->limit(60, '').($signed ? '-signed' : '').'.pdf';

        return $documents->disk($agreement)->download($path, $name, ['X-Content-Type-Options' => 'nosniff']);
    }

    /** HTML preview of a template-based draft (rendered in a sandboxed iframe). */
    public function preview(Request $request, Agreement $agreement, AgreementRenderer $renderer): \Illuminate\Http\Response
    {
        /** @var User $user */
        $user = $request->user();
        Gate::authorize(Permission::AgreementsManage->value, $agreement->entity_id);
        if ($agreement->body_html !== null) {
            // Shown with the details this viewer may not see masked (not saved).
            $agreement->body_html = $renderer->mask($agreement->body_html, $agreement, AgreementRenderer::withheldFor($user, $agreement));
        }

        return response(view('agreements.document', ['agreement' => $agreement, 'signers' => collect(), 'certificate' => false])->render(), 200, [
            // Framed by the agreement page itself (sandboxed iframe), nowhere else.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; frame-ancestors 'self'",
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Who the agreement is with, for the pages: a person or a counterparty.
     *
     * @return array{person: array{id: int, name: string}|null, counterparty: array{id: int, name: string}|null}
     */
    private static function party(Agreement $agreement): array
    {
        return [
            'person' => $agreement->person ? ['id' => $agreement->person->id, 'name' => $agreement->person->displayName()] : null,
            'counterparty' => $agreement->counterparty ? ['id' => $agreement->counterparty->id, 'name' => $agreement->counterparty->name] : null,
        ];
    }

    /** @return array{id: int, name: string, legalName: string, email: string|null} */
    private static function personProps(Person $person): array
    {
        return ['id' => $person->id, 'name' => $person->displayName(), 'legalName' => $person->legal_name, 'email' => $person->email];
    }

    /** @return array{id: int, name: string, email: string|null} */
    private static function counterpartyProps(Counterparty $counterparty): array
    {
        return ['id' => $counterparty->id, 'name' => $counterparty->name, 'email' => $counterparty->email];
    }

    /** A recorded agreement still open waits for the person's confirmation, not a signature. */
    private static function statusLabel(Agreement $agreement): string
    {
        return $agreement->isRecorded() && $agreement->status->isOpen() ? __('Awaiting confirmation') : $agreement->status->label();
    }

    /** The person sees their agreements once sent (drafts are HR's work in progress). */
    private function isOwnSentAgreement(User $user, Agreement $agreement): bool
    {
        // A counterparty agreement has no person: nobody sees it as their own.
        return $agreement->status !== AgreementStatus::Draft && $agreement->person !== null && PeopleAccess::isSelf($user, $agreement->person);
    }

    /** The stored text reveals details this user may not see. */
    private function bodyHiddenFrom(User $user, Agreement $agreement, AgreementRenderer $renderer): bool
    {
        return $agreement->body_html !== null
            && $renderer->revealed($agreement->body_html, $agreement, AgreementRenderer::withheldFor($user, $agreement)) !== [];
    }

    /**
     * A text filled in from the engagement and pay must not stay when they
     * change (it would show the previous pay): fill it in again from the
     * template instead. A typed text still showing the previous pay counts too.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertTextMatchesLinks(Agreement $agreement, array $data, Request $request, AgreementRenderer $renderer): void
    {
        $engagementChanged = (int) ($data['engagement_id'] ?? 0) !== (int) $agreement->engagement_id;
        $payChanged = (int) ($data['compensation_id'] ?? 0) !== (int) $agreement->compensation_id;
        if ($agreement->body_html === null || ($data['keep_body'] ?? false) || $request->hasFile('document') || (! $engagementChanged && ! $payChanged)) {
            return;
        }
        $rerendered = blank($data['body_html'] ?? null) && filled($data['template_id'] ?? null);
        if ($rerendered) {
            return;
        }

        $body = filled($data['body_html'] ?? null) ? (string) $data['body_html'] : $agreement->body_html;
        $oldPay = $payChanged ? $renderer->values($agreement)['compensation.amount'] : null;
        if ($renderer->filledFromLinks($agreement) || (filled($oldPay) && str_contains($body, e((string) $oldPay)))) {
            throw ValidationException::withMessages(['body_html' => __('The text was filled in for the previous engagement or pay. Choose “From a template” to fill it in again.')]);
        }
    }

    private function authorizeDraft(User $user, Agreement $agreement): void
    {
        Gate::forUser($user)->authorize(Permission::AgreementsManage->value, $agreement->entity_id);

        if ($agreement->status !== AgreementStatus::Draft) {
            throw ValidationException::withMessages(['agreement' => __('Only drafts can be changed. Void it and create a new one.')]);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Agreement $agreement = null): array
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            // With a person or with a counterparty, never both.
            'person_id' => ['nullable', 'required_without:counterparty_id', 'prohibits:counterparty_id', 'integer', 'exists:persons,id'],
            'counterparty_id' => ['nullable', 'required_without:person_id', 'integer', 'exists:counterparties,id'],
            'engagement_id' => ['nullable', 'integer', 'exists:engagements,id'],
            'compensation_id' => ['nullable', 'integer', 'exists:compensations,id'],
            'template_id' => ['nullable', 'integer', 'exists:agreement_templates,id'],
            // People and counterparties are offered different types.
            'type' => ['required', DocumentTypes::rule($request->filled('counterparty_id') ? DocumentTypes::COUNTERPARTIES : DocumentTypes::PEOPLE, $agreement?->type)],
            'title' => ['required', 'string', 'max:255'],
            'effective_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_date'],
            'auto_renew' => ['required', 'boolean'],
            'sequential' => ['required', 'boolean'],
            'body_html' => ['nullable', 'string', 'max:200000'],
            'fields' => ['nullable', 'array', 'max:50'],
            'fields.*' => ['nullable', 'string', 'max:1000'],
            'document' => ['nullable', 'file', 'mimes:pdf', 'max:20480'],
            'signers' => ['array', 'max:10'],
            'signers.*.role' => ['required', Rule::in(['employee', 'company', 'counterparty'])],
            'signers.*.person_id' => ['nullable', 'integer', 'exists:persons,id'],
            'signers.*.name' => ['required', 'string', 'max:255'],
            // Someone who already signed the uploaded PDF elsewhere isn't mailed.
            'signers.*.email' => ['nullable', 'required_unless:signers.*.signed_outside,true', 'email', 'max:255'],
            'signers.*.signed_outside' => ['sometimes', 'boolean'],
        ], [], [
            // Readable names instead of "signers.1.email".
            'signers.*.email' => __('signer’s email'),
            'signers.*.name' => __('signer’s name'),
            'signers.*.role' => __('signer’s role'),
        ]);

        // Only {{fill.name}} values; blanks are dropped so the field stays visible.
        $fields = [];
        foreach ((array) ($data['fields'] ?? []) as $name => $value) {
            if (is_string($name) && preg_match('/^[a-z_]+$/', $name) === 1 && filled($value)) {
                $fields[$name] = trim((string) $value);
            }
        }
        $data['fields'] = $fields ?: null;
        if (blank($data['template_id'] ?? null)) {
            // Written text or an upload: keep what the template was filled with.
            unset($data['fields']);
        }

        if ($agreement !== null && (int) $data['entity_id'] !== $agreement->entity_id) {
            throw ValidationException::withMessages(['entity_id' => __('A draft stays in its entity.')]);
        }
        /** @var User $user */
        $user = $request->user();
        // Before any check on people, signers or counterparties: their errors
        // must not tell someone about a company they cannot manage.
        Gate::forUser($user)->authorize(Permission::AgreementsManage->value, (int) $data['entity_id']);
        $entityId = (int) $data['entity_id'];

        foreach ($data['signers'] ?? [] as $i => $signer) {
            if (($signer['signed_outside'] ?? false) && ! $this->isUpload($request, $data, $agreement)) {
                throw ValidationException::withMessages(["signers.$i.signed_outside" => __('Only an uploaded PDF can already carry signatures.')]);
            }
        }

        if (filled($data['counterparty_id'] ?? null)) {
            return $this->validatedForCounterparty($data, $agreement, $entityId);
        }
        if ($agreement !== null && $agreement->isWithCounterparty()) {
            throw ValidationException::withMessages(['person_id' => __('A draft stays with its counterparty.')]);
        }
        $data['counterparty_id'] = null;

        // Engagement and pay must belong to this person and entity.
        if (filled($data['engagement_id'] ?? null) && ! Engagement::query()->whereKey($data['engagement_id'])->where('person_id', $data['person_id'])->where('entity_id', $data['entity_id'])->exists()) {
            throw ValidationException::withMessages(['engagement_id' => __('Choose an engagement of this person in this entity.')]);
        }
        if (filled($data['compensation_id'] ?? null) && ! Compensation::query()->whereKey($data['compensation_id'])->where('engagement_id', $data['engagement_id'] ?? 0)->exists()) {
            throw ValidationException::withMessages(['compensation_id' => __('Choose pay of the selected engagement.')]);
        }
        $person = Person::query()->whereKey($data['person_id'])->firstOrFail();

        // The author must see the person, and the person must belong to the entity.
        if (! PeopleAccess::can($user, $person, Permission::PeopleView)
            || (! in_array($entityId, $person->relatedEntityIds(), true) && ! $user->can(Permission::PeopleView->value))) {
            throw ValidationException::withMessages(['person_id' => __('Choose a person connected to this entity.')]);
        }
        if (filled($data['compensation_id'] ?? null) && ! $user->can(Permission::CompensationView->value, $entityId)) {
            throw ValidationException::withMessages(['compensation_id' => __('You cannot see pay in this entity.')]);
        }

        // Signers are who the records say, not what was typed: the link and
        // code go to the stored address, the certificate shows the stored name.
        foreach ($data['signers'] ?? [] as $i => $signer) {
            if ($signer['role'] === 'counterparty') {
                throw ValidationException::withMessages(["signers.$i.role" => __('Only a counterparty agreement has signers for the other company.')]);
            }
            $data['signers'][$i] = [...$this->resolveSigner($entityId, $person, $signer, $i), 'signed_outside' => (bool) ($signer['signed_outside'] ?? false)];
        }

        return $data;
    }

    /**
     * A contract with a vendor or customer: no person, engagement or pay.
     * Our side signs as usual; their side signs by name and email.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validatedForCounterparty(array $data, ?Agreement $agreement, int $entityId): array
    {
        if ($agreement !== null && ! $agreement->isWithCounterparty()) {
            throw ValidationException::withMessages(['counterparty_id' => __('A draft stays with its person.')]);
        }
        $counterparty = Counterparty::query()->whereKey($data['counterparty_id'])->firstOrFail();
        if ($counterparty->archived_at !== null) {
            throw ValidationException::withMessages(['counterparty_id' => __('This counterparty is archived.')]);
        }
        if (filled($data['engagement_id'] ?? null)) {
            throw ValidationException::withMessages(['engagement_id' => __('An agreement with a counterparty has no engagement.')]);
        }
        if (filled($data['compensation_id'] ?? null)) {
            throw ValidationException::withMessages(['compensation_id' => __('An agreement with a counterparty has no pay.')]);
        }
        $data['person_id'] = null;
        $data['engagement_id'] = null;
        $data['compensation_id'] = null;

        foreach ($data['signers'] ?? [] as $i => $signer) {
            $data['signers'][$i] = [...match ($signer['role']) {
                // Their contact signs through the emailed link and code, as typed.
                'counterparty' => ['role' => 'counterparty', 'person_id' => null, 'user_id' => null, 'name' => trim((string) $signer['name']), 'email' => filled($signer['email'] ?? null) ? mb_strtolower(trim((string) $signer['email'])) : null],
                'company' => $this->resolveSigner($entityId, null, $signer, $i),
                default => throw ValidationException::withMessages(["signers.$i.role" => __('A counterparty agreement is signed by our company and the counterparty.')]),
            }, 'signed_outside' => (bool) ($signer['signed_outside'] ?? false)];
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $signer
     * @return array{role: string, person_id: int|null, user_id: int|null, name: string, email: string}
     */
    private function resolveSigner(int $entityId, ?Person $person, array $signer, int $i): array
    {
        if ($signer['role'] !== 'company') {
            if ($person === null) {
                throw ValidationException::withMessages(["signers.$i.role" => __('A counterparty agreement is signed by our company and the counterparty.')]);
            }
            if (blank($person->email)) {
                throw ValidationException::withMessages(["signers.$i.email" => __('Add an email address to :name first.', ['name' => $person->displayName()])]);
            }

            return ['role' => 'employee', 'person_id' => $person->id, 'user_id' => null, 'name' => $person->legal_name, 'email' => mb_strtolower((string) $person->email)];
        }

        // A signing officer of the entity, at their stored address (not while
        // nobody can see or end their office)…
        if (Modules::on(Module::Structure) && filled($signer['person_id'] ?? null)) {
            $officer = EntityOfficer::query()->activeOn()->with('person')->where('entity_id', $entityId)
                ->where('person_id', $signer['person_id'])->where('can_sign', true)->first();
            if ($officer !== null && filled($officer->person->email)) {
                return ['role' => 'company', 'person_id' => $officer->person_id, 'user_id' => null, 'name' => $officer->person->legal_name, 'email' => mb_strtolower((string) $officer->person->email)];
            }
        }

        // …or an active user allowed to sign for the company.
        $user = User::query()->humans()->where('email', mb_strtolower((string) $signer['email']))->where('is_active', true)->first();
        if ($user !== null && $user->can(Permission::AgreementsSignAsCompany->value, $entityId)) {
            // Contracts carry legal names. The login is kept so they can sign
            // signed in, even without a person record.
            return ['role' => 'company', 'person_id' => $user->person?->id, 'user_id' => $user->id, 'name' => $user->person->legal_name ?? $user->name, 'email' => $user->email];
        }

        throw ValidationException::withMessages(["signers.$i.email" => __('This person cannot sign for the company.')]);
    }

    /**
     * The draft's document is (or becomes) an uploaded PDF: only such a file
     * can carry signatures made before it reached Onse.
     *
     * @param  array<string, mixed>  $data
     */
    private function isUpload(Request $request, array $data, ?Agreement $agreement): bool
    {
        if ($request->hasFile('document')) {
            return true;
        }

        return $agreement !== null && ! $agreement->isGenerated() && $agreement->document_path !== null
            && blank($data['template_id'] ?? null) && blank($data['body_html'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        return collect($data)->only(['entity_id', 'person_id', 'counterparty_id', 'engagement_id', 'compensation_id', 'template_id', 'type', 'title', 'effective_date', 'expiry_date', 'auto_renew', 'sequential', 'fields'])->all();
    }

    /** @param array<string, mixed> $data */
    private function applyDocument(Agreement $agreement, array $data, Request $request, AgreementDocuments $documents): void
    {
        if ($request->hasFile('document')) {
            // Boxes were placed on the previous file.
            $agreement->forceFill(['body_html' => null, 'template_id' => null, 'filled_sensitive' => null, 'placements' => null])->save();
            $documents->storeUpload($agreement, (string) file_get_contents((string) $request->file('document')->getRealPath()));

            return;
        }

        if ($data['keep_body'] ?? false) {
            return;
        }
        $body = $data['body_html'] ?? null;
        $renderer = app(AgreementRenderer::class);
        // Fresh: the engagement / pay just chosen, not the ones loaded before.
        $fresh = $agreement->fresh() ?? $agreement;
        if (blank($body) && filled($data['template_id'] ?? null)) {
            $template = AgreementTemplate::query()->whereKey($data['template_id'])->firstOrFail();
            /** @var User $author */
            $author = $request->user();
            $body = $renderer->renderAndRecord($template->body, $fresh, AgreementRenderer::withheldFor($author, $fresh));
        } elseif (filled($body)) {
            $renderer->record($fresh, (string) $body);
        }

        if (filled($body)) {
            // Re-rendered on send; a stale draft PDF must not be signed.
            $agreement->forceFill(['body_html' => $body, 'filled_sensitive' => $fresh->filled_sensitive, 'document_path' => null, 'document_sha256' => null, 'placements' => null])->save();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $signers
     */
    private function syncSigners(Agreement $agreement, array $signers, ?Person $person): void
    {
        // Who held each position before: boxes follow the signer, not the slot.
        $identity = fn (AgreementSigner $s) => implode('|', [$s->role, $s->person_id, $s->user_id, $s->email]);
        $before = ($agreement->placements ?? []) !== []
            ? $agreement->signers()->get()->mapWithKeys(fn (AgreementSigner $s) => [$s->position => $identity($s)])->all()
            : [];
        $agreement->signers()->delete();

        // Default: the person signs first, then (optionally) the company.
        if ($signers === [] && $person !== null && filled($person->email)) {
            $signers = [['role' => 'employee', 'person_id' => $person->id, 'name' => $person->legal_name, 'email' => $person->email]];
        }

        foreach ($signers as $i => $signer) {
            $agreement->signers()->create([
                'position' => $i + 1,
                'role' => $signer['role'],
                'person_id' => $signer['person_id'] ?? null,
                'user_id' => $signer['user_id'] ?? null,
                'name' => $signer['name'],
                'email' => filled($signer['email'] ?? null) ? mb_strtolower((string) $signer['email']) : null,
                'signed_outside' => (bool) ($signer['signed_outside'] ?? false),
            ]);
        }

        // Boxes follow their signer to its new position; those of signers removed or now signed elsewhere are dropped.
        if ($before !== []) {
            $positions = $agreement->signers()->where('signed_outside', false)->get()
                ->mapWithKeys(fn (AgreementSigner $s) => [$identity($s) => $s->position])->all();
            $kept = [];
            foreach ($agreement->placements ?? [] as $p) {
                $position = $positions[$before[$p['signer']] ?? ''] ?? null;
                if ($position !== null) {
                    $kept[] = ['signer' => (int) $position] + $p;
                }
            }
            $agreement->forceFill(['placements' => $kept ?: null])->save();
        }
    }

    /** @return array<string, mixed> */
    private function formOptions(User $user, ?Person $person, ?int $keep = null, ?string $keepType = null): array
    {
        $entities = Entity::query()->accessibleBy($user, Permission::AgreementsManage)->selectable($keep)->orderBy('code')->get(['id', 'code', 'name']);

        return [
            'entities' => $entities,
            'types' => DocumentTypes::options(DocumentTypes::PEOPLE, $keepType),
            'counterpartyTypes' => DocumentTypes::options(DocumentTypes::COUNTERPARTIES, $keepType),
            'templates' => AgreementTemplate::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'type', 'body'])
                ->map(fn (AgreementTemplate $t) => ['id' => $t->id, 'name' => $t->name, 'type' => $t->type, 'fills' => AgreementRenderer::fills($t->body)])->values(),
            'engagements' => $person && Modules::on(Module::Employment) ? $person->engagements()->with('compensations')->whereIn('entity_id', $entities->pluck('id'))->get()
                ->map(fn (Engagement $e) => [
                    'id' => $e->id,
                    'entityId' => $e->entity_id,
                    'title' => $e->title,
                    'compensations' => $user->can(Permission::CompensationView->value, $e->entity_id)
                        ? $e->compensations->map(fn (Compensation $c) => ['id' => $c->id, 'label' => (string) BigDecimal::of($c->amount)->strippedOfTrailingZeros().' '.$c->currency_code.' '.$c->period->label().' · '.$c->effective_from->toDateString()])->values()
                        : [],
                ])->values() : [],
            // Vendors and customers a contract may be with (their email prefills their signer).
            'counterparties' => Counterparty::query()->active()->orderBy('name')->get(['id', 'name', 'email'])
                ->map(fn (Counterparty $c) => self::counterpartyProps($c))->values(),
            'signatories' => $this->signatories(array_values($entities->map(fn (Entity $e) => $e->id)->all())),
        ];
    }

    /**
     * Who may sign for each entity, as resolveSigner accepts them: active
     * officers with signing rights (and an email), then active users allowed
     * to sign for the company.
     *
     * @param  list<int>  $entityIds
     * @return list<array{entityId: int, personId: int|null, name: string, email: string, title: string|null}>
     */
    private function signatories(array $entityIds): array
    {
        $list = [];
        $officers = Modules::on(Module::Structure)
            ? EntityOfficer::query()->activeOn()->where('can_sign', true)->whereIn('entity_id', $entityIds)->with('person:id,legal_name,email')->get() : [];
        foreach ($officers as $o) {
            if (filled($o->person->email)) {
                $email = mb_strtolower((string) $o->person->email);
                $list["{$o->entity_id}|{$email}"] ??= ['entityId' => $o->entity_id, 'personId' => $o->person_id, 'name' => $o->person->legal_name, 'email' => $email, 'title' => filled($o->title) ? $o->title : $o->role->label()];
            }
        }

        $users = User::query()->humans()->where('is_active', true)->with('person:id,user_id,legal_name')->orderBy('name')->get();
        foreach ($entityIds as $entityId) {
            foreach ($users as $u) {
                $key = "{$entityId}|{$u->email}";
                if (! isset($list[$key]) && $u->can(Permission::AgreementsSignAsCompany->value, $entityId)) {
                    $list[$key] = ['entityId' => $entityId, 'personId' => $u->person?->id, 'name' => $u->person->legal_name ?? $u->name, 'email' => $u->email, 'title' => null];
                }
            }
        }

        return array_values($list);
    }
}
