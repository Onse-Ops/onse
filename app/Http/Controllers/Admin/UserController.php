<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Rbac\ComplianceGuard;
use App\Actions\Rbac\OwnerGuard;
use App\Actions\Rbac\ReplaceManualRoles;
use App\Audit\Audit;
use App\Auth\AuthSettings;
use App\Enums\RoleSource;
use App\Http\Controllers\Controller;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\AdminOptions;
use App\Support\Like;
use App\Support\Locales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = $request->query('status');

        $users = User::query()->humans()
            ->with(['roleAssignments.role', 'roleAssignments.entity'])
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search) {
                Like::orWhereContains($q, 'name', $search);
                Like::orWhereContains($q, 'email', $search);
            }))
            ->when($status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($status === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'isActive' => $user->is_active,
                'ssoLinked' => $user->isSsoLinked(),
                'lastLoginAt' => $user->last_login_at?->toIso8601String(),
                'roles' => $user->roleAssignments->map(fn (RoleAssignment $a) => $this->presentAssignment($a))->values(),
            ]);

        return Inertia::render('admin/users/index', [
            'users' => $users,
            'filters' => ['search' => $search, 'status' => $status],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/users/form', [
            'user' => null,
            ...$this->formOptions(),
        ]);
    }

    public function store(Request $request, ReplaceManualRoles $replaceRoles): RedirectResponse
    {
        $data = $this->validated($request);

        $actor = $request->user();

        $user = DB::transaction(function () use ($data, $replaceRoles, $actor) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'locale' => $data['locale'],
                'is_active' => $data['is_active'],
            ]);
            // An administrator vouches for the address (it may auto-link a person).
            $user->forceFill(['email_verified_at' => now()])->save();

            $replaceRoles->handle($user, $data['assignments'], $actor);

            return $user;
        });

        if (($data['send_password_link'] ?? false) && AuthSettings::localAllowedFor($user->email)) {
            Password::sendResetLink(['email' => $user->email]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User created.')]);

        return to_route('admin.users.edit', $user);
    }

    public function edit(User $user): Response
    {
        abort_if($user->isIntegration(), 404);
        $user->load(['roleAssignments.role', 'roleAssignments.entity']);

        return Inertia::render('admin/users/form', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'locale' => $user->locale,
                'isActive' => $user->is_active,
                'ssoLinked' => $user->isSsoLinked(),
                'hasPassword' => $user->hasLocalPassword(),
                'lastLoginAt' => $user->last_login_at?->toIso8601String(),
                'assignments' => $user->roleAssignments->where('source', RoleSource::Manual)
                    ->map(fn (RoleAssignment $a) => ['role_id' => $a->role_id, 'entity_id' => $a->entity_id])->values(),
                'ssoAssignments' => $user->roleAssignments->where('source', RoleSource::Sso)
                    ->map(fn (RoleAssignment $a) => $this->presentAssignment($a))->values(),
            ],
            ...$this->formOptions(),
            'canSendPasswordLink' => AuthSettings::localAllowedFor($user->email),
            // Owner accounts can only be changed by an owner.
            'canEdit' => ! $user->holdsOwnerRole() || request()->user()->access()->isOwner,
        ]);
    }

    public function update(Request $request, User $user, ReplaceManualRoles $replaceRoles): RedirectResponse
    {
        abort_if($user->isIntegration(), 404);
        $data = $this->validated($request, $user);

        if (! $data['is_active'] && $user->is($request->user())) {
            throw ValidationException::withMessages(['is_active' => __('You cannot deactivate your own account.')]);
        }

        $actor = $request->user();

        if ($user->holdsOwnerRole() && ! $actor->access()->isOwner) {
            abort(403, __('Only an owner can change an owner account.'));
        }

        DB::transaction(function () use ($user, $data, $replaceRoles, $actor) {
            // Before deactivating: serialise with other owner-affecting changes.
            OwnerGuard::lock();
            // Again under the lock: they may have become an owner just now.
            abort_if($user->holdsOwnerRole() && ! $actor->access()->isOwner, 403, __('Only an owner can change an owner account.'));

            $takesOver = $data['email'] !== $user->email ? 'email' : ($data['is_active'] && ! $user->is_active ? 'is_active' : null);
            if ($takesOver !== null && ! $user->is($actor) && ! ComplianceGuard::covers($actor, $user)) {
                throw ValidationException::withMessages([$takesOver => $takesOver === 'email'
                    ? __('This account has access to compliance files. Only someone who has the same access, or an owner, can change its email.')
                    : __('This account has access to compliance files. Only someone who has the same access, or an owner, can activate it.')]);
            }

            $user->update([
                'name' => $data['name'],
                'email' => $data['email'],
                'locale' => $data['locale'],
                'is_active' => $data['is_active'],
            ]);
            if ($user->wasChanged('email')) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            // Also enforces "at least one active owner remains" — which covers
            // deactivating the last owner, since it runs after the update.
            $replaceRoles->handle($user, $data['assignments'], $actor);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('User saved.')]);

        return to_route('admin.users.edit', $user);
    }

    public function sendPasswordLink(Request $request, User $user): RedirectResponse
    {
        abort_if($user->isIntegration(), 404);
        abort_unless(AuthSettings::localAllowedFor($user->email), 404);
        abort_if($user->holdsOwnerRole() && ! $request->user()->access()->isOwner, 403);

        $status = Password::sendResetLink(['email' => $user->email]);
        Audit::log('password_link_sent', $user, ['sent' => $status === Password::RESET_LINK_SENT]);

        Inertia::flash('toast', $status === Password::RESET_LINK_SENT
            ? ['type' => 'success', 'message' => __('Password link sent to :email.', ['email' => $user->email])]
            : ['type' => 'error', 'message' => __($status)]);

        return back();
    }

    /**
     * @return array{name: string, email: string, locale: string, is_active: bool, send_password_link?: bool, assignments: list<array{role_id: int, entity_id?: int|null}>}
     */
    private function validated(Request $request, ?User $user = null): array
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);

        /** @var array{name: string, email: string, locale: string, is_active: bool, send_password_link?: bool, assignments?: list<array{role_id: int, entity_id?: int|null}>} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($user?->id)],
            'locale' => ['required', Rule::in(Locales::supported())],
            'is_active' => ['required', 'boolean'],
            'send_password_link' => ['sometimes', 'boolean'],
            'assignments' => ['present', 'array', 'max:100'],
            'assignments.*.role_id' => ['required', 'integer', 'exists:roles,id'],
            'assignments.*.entity_id' => ['nullable', 'integer', 'exists:entities,id'],
        ]);

        $data['assignments'] ??= [];

        return $data;
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'roles' => AdminOptions::roles(),
            'entities' => AdminOptions::entities(),
            'locales' => config('onse.locales'),
            // For a new user the email is not known yet: only offer the link
            // when password sign-in is on for everyone.
            'canSendPasswordLink' => AuthSettings::localEnabled(),
            'canEdit' => true,
        ];
    }

    /** @return array{role: string, entity: string|null, source: string} */
    private function presentAssignment(RoleAssignment $a): array
    {
        return ['role' => $a->role->label, 'entity' => $a->entity?->code, 'source' => $a->source->value];
    }
}
