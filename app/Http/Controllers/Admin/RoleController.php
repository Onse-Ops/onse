<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Rbac\ComplianceGuard;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Modules\Modules;
use App\Support\AdminOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    public function index(): Response
    {
        $permissionCounts = DB::table('role_permissions')->select('role_id', DB::raw('count(*) as total'))
            ->groupBy('role_id')->pluck('total', 'role_id');

        return Inertia::render('admin/roles/index', [
            'roles' => Role::query()->withCount('assignments')->orderByDesc('is_system')->orderBy('id')->get()
                ->map(fn (Role $role) => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'label' => $role->label,
                    'description' => $role->description,
                    'isSystem' => $role->is_system,
                    'isOwner' => $role->isOwner(),
                    'assignmentsCount' => $role->assignments_count,
                    'permissionsCount' => (int) ($permissionCounts[$role->id] ?? 0),
                ]),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/roles/form', [
            'role' => null,
            'catalogue' => AdminOptions::permissionCatalogue(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_-]*$/', 'unique:roles,name'],
            ...$this->commonRules(),
        ]);

        $role = DB::transaction(function () use ($request, $data) {
            $role = Role::create(['name' => $data['name'], 'label' => $data['label'], 'description' => $data['description'] ?? null]);
            $this->syncPermissions($request->user(), $role, $data['permissions']);

            return $role;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role created.')]);

        return to_route('admin.roles.edit', $role);
    }

    public function edit(Role $role): Response
    {
        return Inertia::render('admin/roles/form', [
            'role' => [
                'id' => $role->id,
                'name' => $role->name,
                'label' => $role->label,
                'description' => $role->description,
                'isSystem' => $role->is_system,
                'isOwner' => $role->isOwner(),
                'permissions' => $role->permissions(),
                'hiddenModules' => $role->isOwner() ? [] : AdminOptions::hiddenModulesOf($role),
            ],
            'catalogue' => AdminOptions::permissionCatalogue(),
        ]);
    }

    public function update(Request $request, Role $role): RedirectResponse
    {
        $data = $request->validate($this->commonRules());

        DB::transaction(function () use ($request, $role, $data) {
            $role->update(['label' => $data['label'], 'description' => $data['description'] ?? null]);
            $this->syncPermissions($request->user(), $role, $data['permissions']);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role saved.')]);

        return to_route('admin.roles.edit', $role);
    }

    public function destroy(Role $role): RedirectResponse
    {
        if ($role->is_system) {
            throw ValidationException::withMessages(['role' => __('System roles cannot be deleted.')]);
        }

        if ($role->assignments()->exists() || DB::table('sso_group_mappings')->where('role_id', $role->id)->exists()) {
            throw ValidationException::withMessages(['role' => __('Remove this role from all users and SSO mappings first.')]);
        }

        $role->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Role deleted.')]);

        return to_route('admin.roles.index');
    }

    /** @return array<string, mixed> */
    private function commonRules(): array
    {
        return [
            'label' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(Permission::values())],
        ];
    }

    /**
     * The form doesn't show permissions of modules that are off: those the
     * role has are kept, and none can be added.
     *
     * @param  list<string>  $permissions
     */
    private function syncPermissions(User $actor, Role $role, array $permissions): void
    {
        // Nobody else changes them between reading and saving.
        Role::query()->whereKey($role->id)->lockForUpdate()->first();
        $before = $role->permissions();
        $shown = array_map(fn (Permission $p) => $p->value, array_filter(Permission::cases(), Modules::allow(...)));
        $wanted = [...array_intersect($permissions, $shown), ...array_diff($before, $shown)];
        ComplianceGuard::checkRole($actor, $before, $wanted);
        $role->syncPermissions($wanted);
        $after = $role->permissions();

        if ($before !== $after) {
            activity('rbac')->performedOn($role)->event('permissions_changed')
                ->withProperties(['old' => $before, 'new' => $after])
                ->log('permissions_changed');
        }
    }
}
