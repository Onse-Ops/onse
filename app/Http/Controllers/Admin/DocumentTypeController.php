<?php

namespace App\Http\Controllers\Admin;

use App\Documents\DocumentTypes;
use App\Http\Controllers\Controller;
use App\Models\DocumentType;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Document types: the kinds of agreements and files offered with
 * people, counterparties and companies. Built-in types can be renamed and
 * archived; added ones can be deleted while nothing uses them. Holding-wide
 * settings.manage only (the route says so).
 */
class DocumentTypeController extends Controller
{
    /** "Other" is where untyped uploads land, so these areas always offer it. */
    private const OTHER_AREAS = [DocumentTypes::COUNTERPARTIES, DocumentTypes::COMPANIES];

    public function index(): Response
    {
        $used = DocumentTypes::usage();

        return Inertia::render('admin/document-types', [
            'types' => DocumentTypes::all()
                ->sortBy(fn (DocumentType $t) => [$t->archived_at !== null ? 1 : 0, mb_strtolower($t->label())])
                ->map(fn (DocumentType $t) => [
                    'id' => $t->id,
                    'key' => $t->key,
                    'name' => $t->label(),
                    'areas' => array_values(array_filter(DocumentTypes::AREAS, fn (string $a) => $t->offeredIn($a))),
                    'builtIn' => $t->isBuiltIn(),
                    'locked' => $t->key === DocumentTypes::OTHER,
                    'archived' => $t->archived_at !== null,
                    'used' => $used[$t->key] ?? 0,
                ])->values(),
            'areas' => array_map(fn (string $a) => ['value' => $a, 'label' => DocumentTypes::areaLabel($a)], DocumentTypes::AREAS),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        try {
            DB::transaction(function () use ($data) {
                $type = new DocumentType($data);
                $type->key = $this->freeKey((string) $data['name']);
                $type->save();
            });
        } catch (UniqueConstraintViolationException) {
            // Someone added the same type a moment earlier.
            throw ValidationException::withMessages(['name' => __('A document type with this name already exists.')]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document type added.')]);

        return back();
    }

    public function update(Request $request, DocumentType $type): RedirectResponse
    {
        $data = $this->validated($request, $type);
        // Typing the built-in name back (in any language) keeps it translated.
        if ($data['name'] !== null && DocumentTypes::isDefaultName($type->key, $data['name'])) {
            $data['name'] = null;
        }
        $type->update($data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document type saved.')]);

        return back();
    }

    /** Archive (no longer offered; documents keep it) or bring back. */
    public function archive(Request $request, DocumentType $type): RedirectResponse
    {
        $archive = $request->validate(['archived' => ['required', 'boolean']])['archived'];
        if ($archive && $type->key === DocumentTypes::OTHER) {
            throw ValidationException::withMessages(['type' => __('“Other document” is used for uploads without a type and stays.')]);
        }
        $type->forceFill(['archived_at' => $archive ? now() : null])->save();
        Inertia::flash('toast', ['type' => 'success', 'message' => $archive ? __('Document type archived.') : __('Document type restored.')]);

        return back();
    }

    public function destroy(DocumentType $type): RedirectResponse
    {
        if ($type->isBuiltIn()) {
            throw ValidationException::withMessages(['type' => __('Built-in types can be archived, not deleted.')]);
        }
        $inUse = fn () => ValidationException::withMessages(['type' => __('Documents use this type. Archive it instead.')]);
        try {
            DB::transaction(function () use ($type, $inUse) {
                if (DocumentTypes::isUsed($type->key)) {
                    throw $inUse();
                }
                $type->delete();
            });
        } catch (QueryException $e) {
            // A document took the type in the meantime (Postgres foreign key).
            throw $e->getCode() === '23503' ? $inUse() : $e;
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Document type deleted.')]);

        return back();
    }

    /** @return array{name: string|null, for_people: bool, for_counterparties: bool, for_companies: bool} */
    private function validated(Request $request, ?DocumentType $type = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'areas' => ['required', 'array', 'min:1'],
            'areas.*' => [Rule::in(DocumentTypes::AREAS)],
        ], [], ['areas' => __('where it is used')]);

        $name = trim((string) $data['name']);
        $taken = DocumentTypes::all()->first(fn (DocumentType $t) => $t->id !== $type?->id && mb_strtolower($t->label()) === mb_strtolower($name));
        if ($taken !== null) {
            throw ValidationException::withMessages(['name' => __('A document type with this name already exists.')]);
        }

        $areas = $data['areas'];
        if ($type?->key === DocumentTypes::OTHER && array_diff(self::OTHER_AREAS, $areas) !== []) {
            throw ValidationException::withMessages(['areas' => __('“Other document” is used for uploads without a type, so counterparties and companies keep it.')]);
        }

        return [
            'name' => $name,
            'for_people' => in_array(DocumentTypes::PEOPLE, $areas, true),
            'for_counterparties' => in_array(DocumentTypes::COUNTERPARTIES, $areas, true),
            'for_companies' => in_array(DocumentTypes::COMPANIES, $areas, true),
        ];
    }

    /** A key from the name ("Supplier form" → supplier_form), unique and never reused for another meaning. */
    private function freeKey(string $name): string
    {
        $base = rtrim(Str::limit(Str::slug($name, '_'), 28, ''), '_') ?: 'type';
        $key = $base;
        for ($n = 2; DocumentType::query()->where('key', $key)->exists() || DocumentTypes::defaultLabel($key) !== null; $n++) {
            $key = $base.'_'.$n;
        }

        return $key;
    }
}
