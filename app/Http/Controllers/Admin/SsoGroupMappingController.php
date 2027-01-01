<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Rbac\ComplianceGuard;
use App\Auth\AuthSettings;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\SsoGroupMapping;
use App\Support\AdminOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SsoGroupMappingController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/sso-mappings/index', [
            'mappings' => SsoGroupMapping::query()->with(['role', 'entity'])->orderBy('group')->get()
                ->map(fn (SsoGroupMapping $m) => [
                    'id' => $m->id,
                    'group' => $m->group,
                    'role' => $m->role->label,
                    'entity' => $m->entity?->code,
                ]),
            'roles' => AdminOptions::roles(),
            'entities' => AdminOptions::entities(),
            'sso' => [
                'enabled' => AuthSettings::ssoEnabled(),
                'groupSync' => (bool) config('onse.authentik.group_sync'),
                'callbackUrl' => config('services.authentik.redirect'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['group' => trim((string) $request->input('group'))]);

        $data = $request->validate([
            'group' => ['required', 'string', 'max:255'],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
            'entity_id' => ['nullable', 'integer', 'exists:entities,id'],
        ]);

        $role = Role::query()->whereKey($data['role_id'])->firstOrFail();
        $entityId = $data['entity_id'] ?? null;

        // Mapping a group to owner hands out full control: owners only.
        abort_if($role->isOwner() && ! $request->user()->access()->isOwner, 403, __('Only an owner can map a group to the owner role.'));

        if ($role->isOwner() && $entityId !== null) {
            throw ValidationException::withMessages(['entity_id' => __('The owner role can only be granted for all entities.')]);
        }

        ComplianceGuard::checkMapping($request->user(), $role, $entityId === null ? null : (int) $entityId);

        $duplicate = SsoGroupMapping::query()
            ->whereRaw('lower("group") = ?', [mb_strtolower($data['group'])])
            ->where('role_id', $role->id)
            ->where(fn ($q) => $entityId === null ? $q->whereNull('entity_id') : $q->where('entity_id', $entityId))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages(['group' => __('This mapping already exists.')]);
        }

        SsoGroupMapping::create(['group' => $data['group'], 'role_id' => $role->id, 'entity_id' => $entityId]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mapping added. It applies from each user\'s next SSO sign-in.')]);

        return back();
    }

    public function destroy(Request $request, SsoGroupMapping $ssoMapping): RedirectResponse
    {
        abort_if($ssoMapping->role->isOwner() && ! $request->user()->access()->isOwner, 403, __('Only an owner can map a group to the owner role.'));

        $ssoMapping->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mapping removed.')]);

        return back();
    }
}
