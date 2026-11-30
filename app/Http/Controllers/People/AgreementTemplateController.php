<?php

namespace App\Http\Controllers\People;

use App\Enums\AgreementType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\AgreementTemplate;
use App\People\AgreementRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Holding-wide agreement templates (agreements.manage in any entity). */
class AgreementTemplateController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::AgreementsManage), 403);

        return Inertia::render('people/agreements/templates', [
            'templates' => AgreementTemplate::query()->orderBy('name')->get()->map(fn (AgreementTemplate $t) => [
                'id' => $t->id, 'name' => $t->name, 'type' => $t->type->value, 'typeLabel' => $t->type->label(), 'body' => $t->body, 'isActive' => $t->is_active,
            ]),
            'types' => AgreementType::options(),
            'fields' => AgreementRenderer::FIELDS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::AgreementsManage), 403);
        AgreementTemplate::query()->create($this->validated($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Template saved.')]);

        return back();
    }

    public function update(Request $request, AgreementTemplate $template): RedirectResponse
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::AgreementsManage), 403);
        $template->update($this->validated($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Template saved.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(AgreementType::class)],
            'body' => ['required', 'string', 'max:200000'],
            'is_active' => ['required', 'boolean'],
        ]);
    }
}
