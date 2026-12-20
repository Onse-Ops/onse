<?php

namespace App\Http\Controllers\Finance;

use App\Counterparties\CounterpartyDocumentAccess;
use App\Counterparties\CounterpartyDocuments;
use App\Documents\DocumentTypes;
use App\Enums\EntityStatus;
use App\Http\Controllers\Controller;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\Entity;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * A counterparty's contracts and papers. Every file belongs to one of our
 * companies, and CounterpartyDocumentAccess decides on it by that company.
 */
class CounterpartyDocumentController extends Controller
{
    public function store(Request $request, Counterparty $counterparty, CounterpartyDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->mergeIfMissing(['type' => DocumentTypes::OTHER]);
        $data = $request->validate([
            ...$this->rules(),
            'entity_id' => ['required', 'integer', Rule::exists('entities', 'id')],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,heic,heif,doc,docx,xls,xlsx,odt,ods,txt', 'max:20480'],
        ]);
        abort_unless(CounterpartyDocumentAccess::canManageFor($user, (int) $data['entity_id']), 403);
        if ($counterparty->archived_at !== null) {
            throw ValidationException::withMessages(['file' => __('This counterparty is archived.')]);
        }
        if (Entity::query()->whereKey($data['entity_id'])->value('status') === EntityStatus::Liquidated) {
            throw ValidationException::withMessages(['entity_id' => __('This company is liquidated.')]);
        }

        $documents->store($user, $counterparty, $request->file('file'), $data);
        if (! $request->boolean('batch')) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Document uploaded.')]);
        }

        return back();
    }

    public function show(Request $request, CounterpartyDocument $document, CounterpartyDocuments $documents): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(CounterpartyDocumentAccess::canView($user, $document), 403);

        $inline = in_array($document->mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain'], true);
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

    public function update(Request $request, CounterpartyDocument $document, CounterpartyDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(CounterpartyDocumentAccess::canManage($user, $document), 403);

        $documents->update($user, $document, $request->validate($this->rules($document->type)));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document saved.')]);

        return back();
    }

    public function destroy(Request $request, CounterpartyDocument $document, CounterpartyDocuments $documents): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(CounterpartyDocumentAccess::canManage($user, $document), 403);

        $documents->delete($user, $document);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document removed.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function rules(?string $keep = null): array
    {
        return [
            'type' => ['required', DocumentTypes::rule(DocumentTypes::COUNTERPARTIES, $keep)],
            'title' => ['nullable', 'string', 'max:160'],
            'issued_on' => ['nullable', 'date_format:Y-m-d'],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
        ];
    }
}
