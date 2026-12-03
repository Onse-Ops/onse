<?php

namespace App\Http\Controllers\Finance;

use App\Actions\SetArchived;
use App\Enums\CounterpartyKind;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Counterparty;
use App\Support\IsoCodes;
use App\Support\Like;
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
        abort_unless($request->user()->access()->canAnywhere(Permission::FinanceView), 403);

        $search = trim((string) $request->query('search', ''));
        $archived = $request->boolean('archived');

        return Inertia::render('finance/counterparties/index', [
            'counterparties' => Counterparty::query()
                ->withCount('lines')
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
                    'login' => $c->login,
                    'notes' => $c->notes,
                    'archived' => $c->archived_at !== null,
                    'linesCount' => $c->lines_count,
                ]),
            'filters' => ['search' => $search, 'archived' => $archived],
            'kinds' => CounterpartyKind::options(),
            'countries' => IsoCodes::countries(),
            'canManage' => $request->user()->access()->canAnywhere(Permission::FinancePost),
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
