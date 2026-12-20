<?php

namespace App\Http\Controllers\Holding;

use App\Documents\DocumentTypes;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\EntityDocument;
use App\Models\User;
use App\Support\Holding\EntityDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Company documents: anyone who sees the company reads them; its managers
 * upload, edit the details of and remove them.
 */
class EntityDocumentController extends Controller
{
    public function store(Request $request, Entity $entity, EntityDocuments $documents): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        // Dropped in a batch, a file comes without a category: it is "other"
        // until someone sorts it (see EntityDocuments::store for its name).
        $request->mergeIfMissing(['type' => DocumentTypes::OTHER]);
        $data = $request->validate([
            ...$this->rules(),
            // Scans and office files; kept exactly as uploaded (encrypted).
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic,heif,doc,docx,xls,xlsx,odt,ods,txt', 'max:20480'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $documents->store($user, $entity, $request->file('file'), $data);
        // A batch sends one file per request and says "done" itself.
        if (! $request->boolean('batch')) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Document uploaded.')]);
        }

        return back();
    }

    public function show(EntityDocument $document, EntityDocuments $documents): Response
    {
        Gate::authorize(Permission::EntitiesView->value, $document->entity);

        $inline = in_array($document->mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain'], true);
        // ASCII fallback plus the original name for browsers that read RFC 5987.
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '-', $document->original_name) ?: 'document';

        return response($documents->contents($document), 200, [
            'Content-Type' => $document->mime,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($document->original_name),
            'X-Content-Type-Options' => 'nosniff',
            // Opened inline on our origin: no scripts, no forms, no requests.
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function update(Request $request, EntityDocument $document, EntityDocuments $documents): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $document->entity);

        /** @var User $user */
        $user = $request->user();
        $documents->update($user, $document, $request->validate($this->rules($document->type)));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document saved.')]);

        return back();
    }

    public function destroy(Request $request, EntityDocument $document, EntityDocuments $documents): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $document->entity);

        /** @var User $user */
        $user = $request->user();
        $documents->delete($user, $document);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document removed.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function rules(?string $keep = null): array
    {
        return [
            'type' => ['required', DocumentTypes::rule(DocumentTypes::COMPANIES, $keep)],
            'title' => ['nullable', 'string', 'max:160'],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
        ];
    }
}
