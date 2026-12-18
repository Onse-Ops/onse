<?php

namespace App\Http\Controllers\People;

use App\Compliance\ComplianceAccess;
use App\Enums\PersonDocumentType;
use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\User;
use App\People\PersonDocuments;
use App\Support\IsoCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * A person's document scans: uploaded by the person (portal wizard), a
 * people manager or, for officers and beneficial owners, compliance.
 * Every check goes through ComplianceAccess.
 */
class PersonDocumentController extends Controller
{
    public function store(Request $request, Person $person, PersonDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Nothing about the person is confirmed to someone who sees none of it.
        abort_unless(ComplianceAccess::canViewSomeOf($user, $person) || ComplianceAccess::canUpload($user, $person, PersonDocumentType::Passport, null), 403);

        $request->merge(['country' => $request->filled('country') ? mb_strtoupper(trim((string) $request->input('country'))) : null]);
        $data = $request->validate([
            'type' => ['required', Rule::enum(PersonDocumentType::class)],
            'entity_id' => ['nullable', 'integer', 'exists:entities,id'],
            'number' => ['nullable', 'string', 'max:64'],
            'country' => ['nullable', Rule::in(IsoCodes::countries())],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'description' => ['nullable', 'string', 'max:500'],
            // Phone photos (HEIC) are fine: the file is kept as uploaded.
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic,heif', 'max:10240'],
        ]);

        $type = PersonDocumentType::from($data['type']);
        $entityId = isset($data['entity_id']) ? (int) $data['entity_id'] : null;
        abort_unless(ComplianceAccess::canUpload($user, $person, $type, $entityId), 403);

        $documents->store($user, $person, $request->file('file'), $data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document uploaded.')]);

        return back();
    }

    public function show(Request $request, PersonDocument $document, PersonDocuments $documents): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ComplianceAccess::canViewDocument($user, $document), 403);

        $ext = pathinfo($document->original_name, PATHINFO_EXTENSION);
        $name = str_replace(' ', '-', $document->type->value).'-'.$document->person_id.($ext !== '' ? '.'.$ext : '');
        $inline = in_array($document->mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true);

        return response($documents->contents($user, $document), 200, [
            'Content-Type' => $document->mime,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function verify(Request $request, PersonDocument $document, PersonDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ComplianceAccess::canManageDocument($user, $document), 403);

        $verified = $request->boolean('verified', true);
        $documents->setVerified($user, $document, $verified);
        Inertia::flash('toast', ['type' => 'success', 'message' => $verified ? __('Document verified.') : __('Verification removed.')]);

        return back();
    }

    public function destroy(Request $request, PersonDocument $document, PersonDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(ComplianceAccess::canDelete($user, $document), 403);

        $documents->delete($user, $document);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document removed.')]);

        return back();
    }

    /**
     * The person's documents this user may see (person page and portal
     * wizard), optionally only those that count for one company.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(User $user, Person $person, ?int $forEntityId = null): array
    {
        return array_values($person->documents()->with(['verifiedBy:id,name', 'entity:id,name', 'person'])
            ->when($forEntityId !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('entity_id')->orWhere('entity_id', $forEntityId)))
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->filter(fn (PersonDocument $d) => ComplianceAccess::canViewDocument($user, $d))
            ->map(fn (PersonDocument $d) => self::row($user, $d))->all());
    }

    /** @return array<string, mixed> */
    public static function row(User $user, PersonDocument $d): array
    {
        return [
            'id' => $d->id,
            'type' => $d->type->value,
            'typeLabel' => $d->type->label(),
            'number' => $d->number,
            'country' => $d->country,
            'issuedOn' => $d->issued_on?->toDateString(),
            'expiresOn' => $d->expires_on?->toDateString(),
            'expired' => $d->isExpired(),
            'description' => $d->description,
            'entityName' => $d->entity?->name,
            'name' => $d->original_name,
            'size' => $d->size,
            'uploadedAt' => $d->created_at->toIso8601String(),
            'verifiedAt' => $d->verified_at?->toIso8601String(),
            'verifiedBy' => $d->verifiedBy?->name,
            'canVerify' => ComplianceAccess::canManageDocument($user, $d),
            'canDelete' => ComplianceAccess::canDelete($user, $d),
        ];
    }
}
