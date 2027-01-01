<?php

namespace App\Http\Controllers\Finance;

use App\Actions\SetArchived;
use App\Commitments\CommitmentList;
use App\Counterparties\CounterpartyDocumentAccess;
use App\Counterparties\CounterpartySummary;
use App\Documents\DocumentTypes;
use App\Enums\CounterpartyKind;
use App\Enums\EntityStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Agreement;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\Entity;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\IsoCodes;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Holding-wide vendors and customers.
 */
class CounterpartyController extends Controller
{
    public function index(Request $request): Response
    {
        // Agreement managers keep contracts here too (CounterpartyDocumentAccess).
        abort_unless(CounterpartyDocumentAccess::canOpenCounterparties($request->user()), 403);

        // Without finance anywhere (agreement managers): no internal notes,
        // vendor-site logins or ledger activity.
        $finance = $request->user()->access()->canAnywhere(Permission::FinanceView);
        $search = trim((string) $request->query('search', ''));
        $archived = $request->boolean('archived');

        return Inertia::render('finance/counterparties/index', [
            'counterparties' => Counterparty::query()
                ->when($finance, fn ($q) => $q->withCount('lines'))
                ->when($search !== '', fn ($q) => $q->where(fn ($w) => Like::orWhereContains($w, 'name', $search)))
                ->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
                ->orderBy('name')
                ->paginate(50)
                ->withQueryString()
                ->through(fn (Counterparty $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'kind' => $c->kind->value,
                    'kindLabel' => $c->kind->label(),
                    'taxId' => $c->tax_id,
                    'address' => $c->address,
                    'country' => $c->country,
                    'email' => $c->email,
                    'website' => $c->website,
                    'login' => $finance ? $c->login : null,
                    'notes' => $finance ? $c->notes : null,
                    'archived' => $c->archived_at !== null,
                    'linesCount' => $finance ? $c->lines_count : null,
                ]),
            'filters' => ['search' => $search, 'archived' => $archived],
            'kinds' => CounterpartyKind::options(),
            'countries' => IsoCodes::countries(),
            'canManage' => $request->user()->access()->canAnywhere(Permission::FinancePost),
        ]);
    }

    /**
     * One counterparty: details and the papers of the companies the viewer
     * has access to (each file belongs to one of ours).
     */
    public function show(Request $request, Counterparty $counterparty): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(CounterpartyDocumentAccess::canOpenCounterparties($user), 403);

        $readable = CounterpartyDocumentAccess::entityIds($user);
        $writable = CounterpartyDocumentAccess::entityIds($user, CounterpartyDocumentAccess::WRITE);
        $today = CarbonImmutable::today();

        $documents = CounterpartyDocument::query()->with(['uploadedBy:id,name', 'entity:id,name'])
            ->where('counterparty_id', $counterparty->id)
            ->when($readable !== null, fn ($q) => $q->whereIn('entity_id', $readable))
            ->orderByRaw('expires_on is null')->orderBy('type')->orderByDesc('issued_on')->orderByDesc('id')
            ->get()
            ->map(fn (CounterpartyDocument $d) => [
                'id' => $d->id,
                'context' => $d->entity->name,
                'entityId' => $d->entity_id,
                'canManage' => CounterpartyDocumentAccess::canManage($user, $d),
                'type' => $d->type,
                'typeLabel' => DocumentTypes::label($d->type),
                'title' => $d->title,
                'name' => $d->displayName(),
                'issuedOn' => $d->issued_on?->toDateString(),
                'expiresOn' => $d->expires_on?->toDateString(),
                'expiresInDays' => $d->expires_on !== null ? (int) $today->diffInDays($d->expires_on, false) : null,
                'originalName' => $d->original_name,
                'size' => $d->size,
                'uploadedBy' => $d->uploadedBy?->name,
                'uploadedAt' => $d->created_at->toIso8601String(),
                'url' => route('finance.counterparties.documents.show', $d),
            ])->values()->all();

        $companies = Entity::query()
            ->when($writable !== null, fn ($q) => $q->whereIn('id', $writable))
            ->where('status', '<>', EntityStatus::Liquidated->value)
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn (Entity $e) => ['id' => $e->id, 'name' => $e->name])->values()->all();

        // Contracts with them: agreements of the companies where the viewer manages agreements.
        $agreementEntities = $user->access()->entityIdsWith(Permission::AgreementsManage);
        $agreements = $user->access()->canAnywhere(Permission::AgreementsManage)
            ? Agreement::query()->with('entity:id,name')
                ->where('counterparty_id', $counterparty->id)
                ->when($agreementEntities !== null, fn ($q) => $q->whereIn('entity_id', $agreementEntities))
                ->orderByDesc('updated_at')->limit(100)->get()
                ->map(fn (Agreement $a) => [
                    'id' => $a->id,
                    'title' => $a->title,
                    'entity' => $a->entity->name,
                    'status' => $a->status->value,
                    'statusLabel' => $a->status->label(),
                    'expiryDate' => $a->expiry_date?->toDateString(),
                ])->values()->all()
            : [];

        return Inertia::render('finance/counterparties/show', [
            'counterparty' => [
                'id' => $counterparty->id,
                'name' => $counterparty->name,
                'kind' => $counterparty->kind->value,
                'kindLabel' => $counterparty->kind->label(),
                'taxId' => $counterparty->tax_id,
                'address' => $counterparty->address,
                'country' => $counterparty->country,
                'email' => $counterparty->email,
                'website' => $counterparty->website,
                'login' => $user->access()->canAnywhere(Permission::FinanceView) ? $counterparty->login : null,
                'notes' => $user->access()->canAnywhere(Permission::FinanceView) ? $counterparty->notes : null,
                'archived' => $counterparty->archived_at !== null,
            ],
            'documents' => $documents,
            'documentTypes' => DocumentTypes::options(DocumentTypes::COUNTERPARTIES, array_column($documents, 'type')),
            // Companies the viewer may file papers for.
            'companies' => $companies,
            'kinds' => CounterpartyKind::options(),
            'countries' => IsoCodes::countries(),
            'canEdit' => $user->access()->canAnywhere(Permission::FinancePost),
            'agreements' => $agreements,
            // Money with them in the companies where the viewer reads finances
            // (lazy, so a documents-only reload doesn't rebuild it).
            // What we pay them, or they pay us, on repeat.
            'services' => fn () => Modules::on(Module::Commitments) && $user->access()->canAnywhere(Permission::FinanceView) ? app(CommitmentList::class)->build($user, counterpartyId: $counterparty->id) : null,
            'canAddService' => Modules::on(Module::Commitments) && $counterparty->archived_at === null && $user->access()->canAnywhere(Permission::FinancePost),
            'finance' => fn () => $user->access()->canAnywhere(Permission::FinanceView) ? app(CounterpartySummary::class)->build($user, $counterparty) : null,
            // A new contract needs a company where the viewer manages agreements.
            'canCreateAgreement' => $counterparty->archived_at === null && $user->access()->canAnywhere(Permission::AgreementsManage),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::FinancePost), 403);

        $counterparty = Counterparty::query()->create($this->validated($request));

        // The quick-add from transaction forms wants the new row back.
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['id' => $counterparty->id, 'name' => $counterparty->name], 201);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Counterparty added.')]);

        return back();
    }

    public function update(Request $request, Counterparty $counterparty): RedirectResponse
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::FinancePost), 403);

        $counterparty->update($this->validated($request, $counterparty));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Counterparty saved.')]);

        return back();
    }

    public function archive(Request $request, Counterparty $counterparty, SetArchived $archive): RedirectResponse
    {
        $archive->counterparty($request->user(), $counterparty);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Counterparty $counterparty = null): array
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'country' => $request->filled('country') ? mb_strtoupper((string) $request->input('country')) : null,
            // "figma.com" is fine to type: add the scheme.
            'website' => $request->filled('website') && ! preg_match('#^https?://#i', trim((string) $request->input('website')))
                ? 'https://'.trim((string) $request->input('website'))
                : ($request->filled('website') ? trim((string) $request->input('website')) : null),
        ]);

        return $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('counterparties', 'name')->ignore($counterparty?->id)],
            'kind' => ['required', Rule::enum(CounterpartyKind::class)],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:500'],
            'country' => ['nullable', Rule::in(IsoCodes::countries())],
            'email' => ['nullable', 'email', 'max:255'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            'login' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }
}
