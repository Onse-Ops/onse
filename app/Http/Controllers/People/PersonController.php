<?php

namespace App\Http\Controllers\People;

use App\Actions\SetArchived;
use App\Compliance\ComplianceAccess;
use App\Compliance\DirectorAccess;
use App\Enums\EngagementType;
use App\Enums\Permission;
use App\Http\Controllers\ActivityController;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\Person;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\Onboarding;
use App\People\PeopleAccess;
use App\People\PersonEngagementData;
use App\People\ProfileCompleteness;
use App\Support\CurrentEntity;
use App\Support\IsoCodes;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The person directory. Access is entity-scoped through connections
 * (engagements, officer roles, shareholdings): people.view in entity X shows
 * the persons connected to X; a global grant shows everyone. Personal
 * identifiers need people.manage for that person.
 */
class PersonController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::PeopleView), 403);

        $search = trim((string) $request->query('search', ''));
        $archived = $request->boolean('archived');
        $current = CurrentEntity::get($request);

        $pending = $request->boolean('pending');
        $canManageAny = $user->access()->canAnywhere(Permission::PeopleManage);

        $query = Person::query()
            ->visibleTo($user, Permission::PeopleView)
            ->withCount(['officerRoles as active_roles_count' => fn ($q) => $q->activeOn()])
            ->withCount(['engagements as active_engagements_count' => fn ($q) => $q->where('status', '!=', 'ended')])
            ->withCount(['shareholdings as active_shareholdings_count' => fn ($q) => $q->activeOn()])
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search) {
                foreach (['legal_name', 'preferred_name', 'email'] as $column) {
                    Like::orWhereContains($q, $column, $search);
                }
            }))
            ->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->active())
            ->when($current, fn ($q, Entity $e) => $q->relatedToEntity($e->id))
            ->orderBy('legal_name');

        // Onboarding status is HR's view: only for people the viewer manages.
        $employment = Modules::on(Module::Employment);
        $row = function (Person $p) use ($user, $canManageAny, $employment) {
            $onboarding = $canManageAny && PeopleAccess::can($user, $p, Permission::PeopleManage)
                ? Onboarding::for($p, $employment && $p->active_engagements_count > 0)
                : null;

            return [
                'id' => $p->id,
                'name' => $p->displayName(),
                'legalName' => $p->legal_name,
                'email' => $p->email,
                'citizenship' => $p->citizenship,
                'hasLogin' => $p->user_id !== null,
                'activeRolesCount' => $p->active_roles_count,
                'activeShareholdingsCount' => $p->active_shareholdings_count,
                'activeEngagementsCount' => $p->active_engagements_count,
                'archived' => $p->archived_at !== null,
                'onboarding' => $onboarding,
            ];
        };

        if ($pending && $canManageAny) {
            // "Still to finish" depends on documents, payout and signatures:
            // worked out per person, so filter the (small) directory in PHP.
            $rows = $query->get()->map($row)->filter(fn (array $r) => ($r['onboarding']['waitingOn'] ?? null) !== null)->values();
            $page = Paginator::resolveCurrentPage();
            $persons = (new LengthAwarePaginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page, ['path' => $request->url()]))->withQueryString();
        } else {
            $persons = $query->paginate(25)->withQueryString()->through($row);
        }

        return Inertia::render('people/persons/index', [
            'persons' => $persons,
            'filters' => ['search' => $search, 'archived' => $archived, 'pending' => $pending],
            'currentEntity' => $current ? ['id' => $current->id, 'code' => $current->code] : null,
            'canManage' => $canManageAny,
            'canAdd' => self::canAdd($user),
        ]);
    }

    public function show(Request $request, Person $person): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(PeopleAccess::can($user, $person, Permission::PeopleView), 403);
        $canManage = PeopleAccess::can($user, $person, Permission::PeopleManage);
        $visible = Entity::query()->accessibleBy($user, Permission::EntitiesView)->pluck('id')->all();
        $today = CarbonImmutable::today();
        $structure = Modules::on(Module::Structure);

        return Inertia::render('people/persons/show', [
            'person' => [
                ...$this->present($person, $canManage),
                // HR notes about you are not for you (people.view alone, e.g. a manager, is not enough).
                ...(PeopleAccess::isSelf($user, $person) && ! $canManage ? ['notes' => null] : []),
                'name' => $person->displayName(),
                'archived' => $person->archived_at !== null,
                'user' => $person->user ? ['id' => $person->user->id, 'name' => $person->user->name, 'email' => $person->user->email] : null,
            ],
            'roles' => ! $structure ? null : $person->officerRoles()->with('entity:id,code,name')->whereIn('entity_id', $visible)
                ->orderByRaw('effective_to is not null')->orderByDesc('effective_from')->get()
                ->map(fn (EntityOfficer $o) => [
                    'id' => $o->id,
                    'entity' => ['id' => $o->entity->id, 'code' => $o->entity->code, 'name' => $o->entity->name],
                    'roleLabel' => $o->role->label(),
                    'title' => $o->title,
                    'canSign' => $o->can_sign,
                    'effectiveFrom' => $o->effective_from->toDateString(),
                    'effectiveTo' => $o->effective_to?->toDateString(),
                    'isActive' => $o->isActiveOn($today),
                ]),
            'shareholdings' => ! $structure ? null : $person->shareholdings()->with('entity:id,code,name')->whereIn('entity_id', $visible)
                ->orderByRaw('effective_to is not null')->orderByDesc('effective_from')->get()
                ->map(fn (EntityOwnership $o) => [
                    'id' => $o->id,
                    'entity' => ['id' => $o->entity->id, 'code' => $o->entity->code, 'name' => $o->entity->name],
                    'percentage' => (string) $o->percentage,
                    'shareClass' => $o->share_class,
                    'effectiveFrom' => $o->effective_from->toDateString(),
                    'effectiveTo' => $o->effective_to?->toDateString(),
                    'isActive' => $o->isActiveOn($today),
                ]),
            ...app(PersonEngagementData::class)->forShow($user, $person),
            'documents' => ComplianceAccess::canViewSomeOf($user, $person) ? PersonDocumentController::rows($user, $person) : null,
            'documentTypes' => ComplianceAccess::uploadableTypes($user, $person),
            'countries' => IsoCodes::countries(),
            'profile' => $canManage ? ProfileCompleteness::for($person) : null,
            'activity' => ActivityController::recent($user, $person->id, 8),
            'canManage' => $canManage,
            'canDelete' => $canManage && ! $person->isReferenced(),
        ]);
    }

    /**
     * Without a global grant a new person starts with an engagement in one of
     * the user's companies, so that needs employment to be on.
     */
    private static function canAdd(User $user): bool
    {
        return $user->can(Permission::PeopleManage->value)
            || (Modules::on(Module::Employment) && $user->access()->canAnywhere(Permission::PeopleManage));
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(self::canAdd($user), 403);

        return Inertia::render('people/persons/form', [
            'person' => null,
            ...$this->formOptions(null),
            // Without a global grant a new person must start with an
            // engagement in an entity the user manages (else they'd vanish).
            'requiresEngagement' => ! $user->can(Permission::PeopleManage->value),
            'engagementEntities' => Entity::query()->accessibleBy($user, Permission::PeopleManage)->selectable()->orderBy('code')->get(['id', 'code', 'name']),
            'engagementTypes' => EngagementType::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless(self::canAdd($user), 403);
        $global = $user->can(Permission::PeopleManage->value);

        $engagement = null;
        // Global people managers may add someone without an engagement; an
        // engagement they did not fill in (no title) is ignored, not an error.
        if (! $global || (Modules::on(Module::Employment) && $request->filled('engagement.title'))) {
            $engagement = $request->validate([
                'engagement.entity_id' => ['required', 'integer', 'exists:entities,id'],
                'engagement.type' => ['required', Rule::enum(EngagementType::class)],
                'engagement.title' => ['required', 'string', 'max:255'],
                'engagement.start_date' => ['required', 'date_format:Y-m-d'],
            ])['engagement'];
            Gate::authorize(Permission::PeopleManage->value, (int) $engagement['entity_id']);
        }

        $person = new Person($this->validated($request));
        $this->applyUserLink($request, $person);
        DB::transaction(function () use ($person, $engagement) {
            $person->save();
            if ($engagement !== null) {
                $person->engagements()->create([...$engagement, 'status' => 'active']);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Person added.')]);

        return to_route('persons.show', $person);
    }

    public function edit(Request $request, Person $person): Response
    {
        abort_unless(PeopleAccess::can($request->user(), $person, Permission::PeopleManage), 403);

        return Inertia::render('people/persons/form', [
            'person' => [...$this->present($person, true), 'user_id' => $person->user_id],
            ...$this->formOptions($person),
        ]);
    }

    public function update(Request $request, Person $person): RedirectResponse
    {
        abort_unless(PeopleAccess::can($request->user(), $person, Permission::PeopleManage), 403);

        $person->fill($this->validated($request, $person));
        DB::transaction(function () use ($request, $person) {
            $this->applyUserLink($request, $person);
            $person->save();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Person saved.')]);

        return to_route('persons.show', $person);
    }

    public function archive(Request $request, Person $person, SetArchived $archive): RedirectResponse
    {
        $archive->person($request->user(), $person);

        Inertia::flash('toast', ['type' => 'success', 'message' => $person->archived_at ? __('Person archived.') : __('Person restored.')]);

        return back();
    }

    public function destroy(Request $request, Person $person): RedirectResponse
    {
        abort_unless(PeopleAccess::can($request->user(), $person, Permission::PeopleManage), 403);

        DB::transaction(function () use ($person) {
            // FOR UPDATE conflicts with the key-share lock a concurrent officer
            // or shareholding insert takes on this row, so the check below
            // cannot miss a reference that is being added right now.
            Person::query()->whereKey($person->id)->lockForUpdate()->first();

            if ($person->isReferenced()) {
                throw ValidationException::withMessages(['person' => __('This person holds or held roles or shares. Archive them instead.')]);
            }

            $person->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Person deleted.')]);

        return to_route('persons.index');
    }

    /**
     * Name search for the officer/shareholder pickers on entity pages.
     */
    public function lookup(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::PeopleView) || $user->access()->canAnywhere(Permission::EntitiesManage) || $user->access()->canAnywhere(Permission::AgreementsManage), 403);

        $q = trim((string) $request->query('q', ''));

        $results = Person::query()->active()
            ->when($q !== '', fn ($query) => $query->where(function ($w) use ($q) {
                Like::orWhereContains($w, 'legal_name', $q);
                Like::orWhereContains($w, 'preferred_name', $q);
            }))
            ->orderBy('legal_name')
            ->limit(20)
            ->get(['id', 'legal_name', 'preferred_name'])
            ->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->displayName(), 'legalName' => $p->legal_name]);

        return response()->json($results);
    }

    /** @return array<string, mixed> */
    private function present(Person $person, bool $withSensitive): array
    {
        return [
            'id' => $person->id,
            'legal_name' => $person->legal_name,
            'preferred_name' => $person->preferred_name,
            'email' => $person->email,
            'phone' => $person->phone,
            'citizenship' => $person->citizenship,
            'tax_residency' => $person->tax_residency,
            'notes' => $person->notes,
            ...($withSensitive ? [
                'date_of_birth' => $person->date_of_birth,
                'tax_id' => $person->tax_id,
                'address' => $person->address,
                'emergency_contact' => $person->emergency_contact,
            ] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(?Person $person): array
    {
        $canLink = request()->user()->can(Permission::UsersManage->value);

        return [
            'countries' => IsoCodes::countries(),
            'canLinkUser' => $canLink,
            'users' => $canLink
                ? User::query()->humans()
                    ->where(fn ($q) => $q->whereDoesntHave('person')->when($person?->user_id, fn ($q2, $id) => $q2->orWhereKey($id)))
                    ->orderBy('name')->get(['id', 'name', 'email'])
                : [],
        ];
    }

    private function applyUserLink(Request $request, Person $person): void
    {
        if (! $request->user()->can(Permission::UsersManage->value) || ! $request->has('user_id')) {
            return;
        }

        $data = $request->validate([
            'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('kind', 'person'), Rule::unique('persons', 'user_id')->ignore($person->id)],
        ]);

        $userId = isset($data['user_id']) ? (int) $data['user_id'] : null;
        DirectorAccess::checkLink($request->user(), $person, $userId);
        $person->user_id = $userId;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Person $person = null): array
    {
        $request->merge([
            'email' => $request->filled('email') ? mb_strtolower(trim((string) $request->input('email'))) : null,
            'citizenship' => $request->filled('citizenship') ? mb_strtoupper(trim((string) $request->input('citizenship'))) : null,
            'tax_residency' => $request->filled('tax_residency') ? mb_strtoupper(trim((string) $request->input('tax_residency'))) : null,
        ]);

        return $request->validate([
            'legal_name' => ['required', 'string', 'max:255'],
            'preferred_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('persons', 'email')->ignore($person?->id)],
            'phone' => ['nullable', 'string', 'max:64'],
            'citizenship' => ['nullable', Rule::in(IsoCodes::countries())],
            'tax_residency' => ['nullable', Rule::in(IsoCodes::countries())],
            'emergency_contact' => ['nullable', 'string', 'max:500'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
    }
}
