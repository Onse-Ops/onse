<?php

namespace App\Http\Controllers\People;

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
 * Identity document scans: uploaded by the person (portal wizard) or a
 * people manager, verified by a people manager.
 */
class PersonDocumentController extends Controller
{
    public function store(Request $request, Person $person, PersonDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PersonDocuments::canView($user, $person), 403);

        $request->merge(['country' => $request->filled('country') ? mb_strtoupper(trim((string) $request->input('country'))) : null]);
        $data = $request->validate([
            'type' => ['required', Rule::enum(PersonDocumentType::class)],
            'number' => ['nullable', 'string', 'max:64'],
            'country' => ['nullable', Rule::in(IsoCodes::countries())],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            // Phone photos (HEIC) are fine: the file is kept as uploaded.
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic,heif', 'max:10240'],
        ]);

        $documents->store($user, $person, $request->file('file'), $data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document uploaded.')]);

        return back();
    }

    public function show(Request $request, PersonDocument $document, PersonDocuments $documents): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PersonDocuments::canView($user, $document->person), 403);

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
        abort_unless(PersonDocuments::canManage($user, $document->person), 403);

        $verified = $request->boolean('verified', true);
        $documents->setVerified($user, $document, $verified);
        Inertia::flash('toast', ['type' => 'success', 'message' => $verified ? __('Document verified.') : __('Verification removed.')]);

        return back();
    }

    public function destroy(Request $request, PersonDocument $document, PersonDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PersonDocuments::canDelete($user, $document), 403);

        $documents->delete($user, $document);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document removed.')]);

        return back();
    }

    /**
     * Rows for the documents list (person page and portal wizard).
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(User $user, Person $person): array
    {
        return array_values($person->documents()->with('verifiedBy:id,name')->get()
            ->map(fn (PersonDocument $d) => [
                'id' => $d->id,
                'type' => $d->type->value,
                'typeLabel' => $d->type->label(),
                'number' => $d->number,
                'country' => $d->country,
                'issuedOn' => $d->issued_on?->toDateString(),
                'expiresOn' => $d->expires_on?->toDateString(),
                'expired' => $d->isExpired(),
                'name' => $d->original_name,
                'size' => $d->size,
                'uploadedAt' => $d->created_at->toIso8601String(),
                'verifiedAt' => $d->verified_at?->toIso8601String(),
                'verifiedBy' => $d->verifiedBy?->name,
                'canDelete' => PersonDocuments::canDelete($user, $d),
            ])->all());
    }
}
