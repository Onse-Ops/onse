<?php

namespace App\Http\Controllers\Holding;

use App\Actions\Holding\DeleteEntity;
use App\Compliance\ComplianceAccess;
use App\Compliance\ComplianceReport;
use App\Documents\DocumentTypes;
use App\Enums\EntityStatus;
use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Enums\PersonDocumentType;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Models\Entity;
use App\Models\EntityDocument;
use App\Models\EntityGroup;
use App\Models\EntityNote;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Payroll\PaymentMethods;
use App\People\TimeOff\WorkCalendar;
use App\Support\CurrentEntity;
use App\Support\Holding\CustomFields;
use App\Support\IsoCodes;
use App\Support\Like;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EntityController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::EntitiesView), 403);

        $search = trim((string) $request->query('search', ''));
        $status = EntityStatus::tryFrom((string) $request->query('status'));
        $structure = Modules::on(Module::Structure);
        $groupId = $structure ? ($request->integer('group') ?: null) : null;

        $visibleIds = $user->access()->entityIdsWith(Permission::EntitiesView);

        $entities = Entity::query()
            ->accessibleBy($user, Permission::EntitiesView)
            ->with('groups:id,name,color')
            ->withCount([
                'officers as officers_count' => fn ($q) => $q->activeOn(),
                // Only subsidiaries the viewer may see.
                'holdings as subsidiaries_count' => fn ($q) => $q->activeOn()
                    ->when($visibleIds !== null, fn ($q2) => $q2->whereIn('entity_id', $visibleIds)),
            ])
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search) {
                foreach (['name', 'code', 'legal_name'] as $column) {
                    Like::orWhereContains($q, $column, $search);
                }
            }))
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->when($groupId, fn ($q, $g) => $q->whereHas('groups', fn ($g2) => $g2->whereKey($g)))
            ->orderBy('code')
            ->get()
            ->map(fn (Entity $e) => [
                'id' => $e->id,
                'code' => $e->code,
                'name' => $e->name,
                'legalName' => $e->legal_name,
                'country' => $e->country,
                'currency' => $e->functional_currency,
                'status' => $e->status->value,
                'statusLabel' => $e->status->label(),
                'groups' => $this->groups($e),
                'officersCount' => $e->officers_count,
                'subsidiariesCount' => $e->subsidiaries_count,
                'logoUrl' => $this->logoUrl($e),
            ]);

        return Inertia::render('holding/entities/index', [
            'entities' => $entities,
            'groups' => $structure ? EntityGroup::query()->orderBy('name')->get(['id', 'name', 'color']) : [],
            'statuses' => $this->statuses(),
            'filters' => ['search' => $search, 'status' => $status?->value, 'group' => $groupId],
            'canCreate' => $user->can(Permission::EntitiesManage->value),
            'currentEntityId' => CurrentEntity::id($request),
        ]);
    }

    public function show(Request $request, Entity $entity, PaymentMethods $methods, ComplianceReport $compliance): Response
    {
        Gate::authorize(Permission::EntitiesView->value, $entity);

        /** @var User $user */
        $user = $request->user();
        $today = CarbonImmutable::today();
        $entity->load(['groups:id,name,color']);

        // Parts of modules that are off are left out of the page.
        $structure = Modules::on(Module::Structure);
        $employment = Modules::on(Module::Employment);

        /** @var Collection<int, EntityOwnership> $shareholders */
        $shareholders = ! $structure ? new Collection : $entity->shareholders()
            ->with(['ownerEntity:id,code,name', 'ownerPerson:id,legal_name,preferred_name'])
            ->orderByRaw('effective_to is not null')->orderByDesc('effective_from')
            ->get();

        $visibleEntityIds = Entity::query()->accessibleBy($user, Permission::EntitiesView)->pluck('id')->all();

        return Inertia::render('holding/entities/show', [
            'entity' => [
                ...$this->present($entity),
                'statusLabel' => $entity->status->label(),
                'groups' => $this->groups($entity),
                'logoUrl' => $this->logoUrl($entity),
            ],
            'shareholders' => $shareholders->map(fn (EntityOwnership $o) => [
                ...$this->presentOwnership($o),
                // An owner entity the viewer may not see is shown redacted, as
                // the structure graph does (the id is kept so edits can keep it).
                'owner' => $o->ownerEntity
                    ? (in_array($o->ownerEntity->id, $visibleEntityIds, true)
                        ? ['kind' => 'entity', 'id' => $o->ownerEntity->id, 'name' => $o->ownerEntity->name, 'code' => $o->ownerEntity->code, 'visible' => true]
                        : ['kind' => 'entity', 'id' => $o->ownerEntity->id, 'name' => null, 'code' => null, 'visible' => false])
                    : ['kind' => 'person', 'id' => $o->owner_person_id, 'name' => $o->ownerPerson?->displayName(), 'code' => null, 'visible' => $user->can(Permission::PeopleView->value)],
                'isActive' => $o->isActiveOn($today),
            ]),
            'subsidiaries' => ! $structure ? [] : $entity->holdings()->activeOn($today)->with('entity:id,code,name')->get()
                ->filter(fn (EntityOwnership $o) => in_array($o->entity_id, $visibleEntityIds, true))
                ->map(fn (EntityOwnership $o) => [
                    'id' => $o->id,
                    'entity' => ['id' => $o->entity->id, 'code' => $o->entity->code, 'name' => $o->entity->name],
                    'percentage' => (string) $o->percentage,
                ])->values(),
            'officers' => ! $structure ? [] : $entity->officers()->with('person:id,legal_name,preferred_name')
                ->orderByRaw('effective_to is not null')->orderBy('role')->get()
                ->map(fn (EntityOfficer $o) => [
                    'id' => $o->id,
                    'person' => ['id' => $o->person_id, 'name' => $o->person->displayName()],
                    'role' => $o->role->value,
                    'roleLabel' => $o->role->label(),
                    'title' => $o->title,
                    'canSign' => $o->can_sign,
                    'effectiveFrom' => $o->effective_from->toDateString(),
                    'effectiveTo' => $o->effective_to?->toDateString(),
                    'notes' => $o->notes,
                    'isActive' => $o->isActiveOn($today),
                ]),
            'totalOwnedToday' => round($shareholders->filter(fn (EntityOwnership $o) => $o->isActiveOn($today))->sum(fn (EntityOwnership $o) => $o->units()) / 10000, 4),
            'officerRoles' => OfficerRole::options(),
            'ownerEntities' => Entity::query()->accessibleBy($user, Permission::EntitiesView)->selectable($shareholders->pluck('owner_entity_id'))->whereKeyNot($entity->id)->orderBy('code')->get(['id', 'code', 'name']),
            'canManage' => $user->can(Permission::EntitiesManage->value, $entity),
            'canViewPeople' => $user->can(Permission::PeopleView->value),
            // How it can pay people: from its accounts and wallets (finance readers only).
            'paysWith' => $employment && $user->can(Permission::FinanceView->value, $entity) ? $methods->forEntities([$entity->id])[$entity->id] : null,
            // Leave allowance, notice period, work week and holidays.
            'peoplePolicy' => $employment && ($user->can(Permission::PeopleView->value, $entity) || $user->can(Permission::PeopleManage->value, $entity)) ? [
                'annualLeaveDays' => $entity->annual_leave_days,
                'carryOverDays' => $entity->leave_carry_over_days,
                'noticePeriodDays' => $entity->notice_period_days,
                'workWeek' => WorkCalendar::workWeek($entity),
                'holidays' => PeoplePolicyController::grouped($entity, $today->startOfYear()),
                'canEdit' => $user->can(Permission::PeopleManage->value, $entity),
            ] : null,
            // Choosing them is for those who manage its accounts.
            'paysWithChoices' => $employment && $user->can(Permission::FinancePost->value, $entity) ? $methods->choices($entity->id) : null,
            'customFields' => CustomFields::present($entity),
            'documents' => $documents = self::documentRows($entity),
            'documentTypes' => DocumentTypes::options(DocumentTypes::COMPANIES, array_column($documents, 'type')),
            'notes' => self::noteRows($user, $entity),
            // Officers' and beneficial owners' KYC files (compliance.view only).
            'compliance' => fn () => ComplianceAccess::canViewCompany($user, $entity) ? [
                ...$compliance->build($user, $entity),
                'documentTypes' => PersonDocumentType::options(),
                'countries' => IsoCodes::countries(),
            ] : null,
        ]);
    }

    /** Tick which bank accounts and wallets pay people. */
    public function updatePaysWith(Request $request, Entity $entity, PaymentMethods $methods): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $entity);

        $data = $request->validate([
            'accounts' => ['present', 'array'],
            'accounts.*' => ['integer', Rule::exists('money_accounts', 'id')->where('entity_id', $entity->id)],
            'wallets' => ['present', 'array'],
            'wallets.*' => ['integer', Rule::exists('wallets', 'id')->where('entity_id', $entity->id)],
            'default_accounts' => ['sometimes', 'array'],
            'default_accounts.*' => ['integer'],
            'default_wallets' => ['sometimes', 'array'],
            'default_wallets.*' => ['integer'],
        ]);
        try {
            $methods->choose($entity->id, array_map('intval', $data['accounts']), array_map('intval', $data['wallets']),
                array_map('intval', $data['default_accounts'] ?? []), array_map('intval', $data['default_wallets'] ?? []));
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payroll accounts saved.')]);

        return back();
    }

    public function create(): Response
    {
        Gate::authorize(Permission::EntitiesManage->value);

        return Inertia::render('holding/entities/form', ['entity' => null, ...$this->formOptions(), 'canSetApprovalLimit' => request()->user()?->can(Permission::FinanceApprove->value) ?? false]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        $data = $this->validated($request);

        $entity = DB::transaction(function () use ($data) {
            $entity = Entity::create($data);
            $entity->groups()->sync($data['groups'] ?? []);

            return $entity;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entity created.')]);

        return to_route('holding.entities.show', $entity);
    }

    public function edit(Entity $entity, DeleteEntity $delete): Response
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        return Inertia::render('holding/entities/form', [
            'entity' => [...$this->present($entity), 'groups' => $entity->groups()->pluck('entity_groups.id'), 'logoUrl' => $this->logoUrl($entity)],
            ...$this->formOptions(),
            'canSetApprovalLimit' => request()->user()?->can(Permission::FinanceApprove->value, $entity) ?? false,
            // Only a holding-wide entity manager removes an entity, and only an empty one.
            'deletable' => request()->user()?->can(Permission::EntitiesManage->value) === true && $delete->blocker($entity) === null,
        ]);
    }

    public function update(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        $data = $this->validated($request, $entity);

        DB::transaction(function () use ($entity, $data, $request) {
            $entity->update($data);

            // Groups are holding-wide; only global entity managers change them.
            // While they are off the form doesn't show them: keep what is set.
            if (Modules::on(Module::Structure) && $request->user()->can(Permission::EntitiesManage->value)) {
                $entity->groups()->sync($data['groups'] ?? []);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entity saved.')]);

        return to_route('holding.entities.show', $entity);
    }

    public function destroy(Entity $entity, DeleteEntity $delete): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        try {
            $delete->handle($entity);
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['entity' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Entity deleted.')]);

        return to_route('holding.entities.index');
    }

    public function updateLogo(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000']]);

        $disk = Storage::disk(config('filesystems.documents'));
        $old = $entity->logo_path;
        $path = $request->file('logo')->store('entities/'.$entity->id, ['disk' => config('filesystems.documents')]);

        $entity->forceFill(['logo_path' => $path])->save();

        if ($old !== null && $old !== $path) {
            $disk->delete($old);
        }

        activity('admin')->performedOn($entity)->event('logo_updated')->log('logo_updated');

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Logo updated.')]);

        return back();
    }

    public function destroyLogo(Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value, $entity);

        if ($entity->logo_path !== null) {
            Storage::disk(config('filesystems.documents'))->delete($entity->logo_path);
            $entity->forceFill(['logo_path' => null])->save();

            activity('admin')->performedOn($entity)->event('logo_removed')->log('logo_removed');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Logo removed.')]);

        return back();
    }

    public function logo(Entity $entity): StreamedResponse
    {
        Gate::authorize(Permission::EntitiesView->value, $entity);
        abort_if($entity->logo_path === null, 404);

        $disk = Storage::disk(config('filesystems.documents'));
        abort_unless($disk->exists($entity->logo_path), 404);

        return $disk->response($entity->logo_path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Versioned by the stored file name (new on every upload), so the
     * long-lived private cache never shows a stale logo.
     */
    private function logoUrl(Entity $entity): ?string
    {
        return $entity->logo_path === null
            ? null
            : route('holding.entities.logo', ['entity' => $entity, 'v' => substr(sha1($entity->logo_path), 0, 10)]);
    }

    /** @return list<array{id: int, name: string, color: string}> */
    private function groups(Entity $entity): array
    {
        return Modules::on(Module::Structure)
            ? array_values($entity->groups->map(fn (EntityGroup $g) => ['id' => $g->id, 'name' => $g->name, 'color' => $g->color])->all())
            : [];
    }

    /** @return array<string, mixed> */
    private function present(Entity $entity): array
    {
        return [
            'id' => $entity->id,
            'code' => $entity->code,
            'name' => $entity->name,
            'legal_name' => $entity->legal_name,
            'legal_form' => $entity->legal_form,
            'country' => $entity->country,
            'functional_currency' => $entity->functional_currency,
            'status' => $entity->status->value,
            'registration_number' => $entity->registration_number,
            'tax_id' => $entity->tax_id,
            'vat_id' => $entity->vat_id,
            'address' => $entity->address,
            'incorporation_date' => $entity->incorporation_date?->toDateString(),
            'fiscal_year_start_month' => $entity->fiscal_year_start_month,
            'expense_approval_threshold' => $entity->expense_approval_threshold !== null ? (string) BigDecimal::of($entity->expense_approval_threshold)->strippedOfTrailingZeros() : '',
            'website' => $entity->website,
            'email' => $entity->email,
            'governing_law' => $entity->governing_law,
            'dispute_courts' => $entity->dispute_courts,
            'custom_fields' => (object) ($entity->custom_fields ?? []),
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function documentRows(Entity $entity): array
    {
        $today = CarbonImmutable::today();

        return array_values($entity->documents()->with('uploadedBy:id,name')
            ->orderByRaw('expires_on is null')->orderBy('type')->orderByDesc('issued_on')->orderByDesc('id')
            ->get()->map(fn (EntityDocument $d) => [
                'id' => $d->id,
                'type' => $d->type,
                'typeLabel' => DocumentTypes::label($d->type),
                'title' => $d->title,
                'name' => $d->displayName(),
                'issuedOn' => $d->issued_on?->toDateString(),
                'expiresOn' => $d->expires_on?->toDateString(),
                // Days left until expiry (negative: expired); null without a date.
                'expiresInDays' => $d->expires_on !== null ? (int) $today->diffInDays($d->expires_on, false) : null,
                'originalName' => $d->original_name,
                'size' => $d->size,
                'uploadedBy' => $d->uploadedBy?->name,
                'uploadedAt' => $d->created_at->toIso8601String(),
                'url' => route('holding.entities.documents.show', $d),
            ])->all());
    }

    /** @return list<array<string, mixed>> */
    private static function noteRows(User $user, Entity $entity): array
    {
        $canManage = $user->can(Permission::EntitiesManage->value, $entity);
        // Holding-wide managers tidy up anyone's notes; others only their own.
        $canModerate = $user->can(Permission::EntitiesManage->value);

        return array_values($entity->noteLog()->with('author:id,name')->latest()->latest('id')->limit(200)->get()
            ->map(fn (EntityNote $n) => [
                'id' => $n->id,
                'body' => $n->body,
                'author' => $n->author?->name,
                'createdAt' => $n->created_at->toIso8601String(),
                'edited' => $n->updated_at->gt($n->created_at->addMinute()),
                'canEdit' => $canManage && $n->author_id === $user->id,
                'canDelete' => $canModerate || ($canManage && $n->author_id === $user->id),
            ])->all());
    }

    /** @return array<string, mixed> */
    private function presentOwnership(EntityOwnership $o): array
    {
        return [
            'id' => $o->id,
            'percentage' => (string) $o->percentage,
            'shareClass' => $o->share_class,
            'shares' => $o->shares,
            'effectiveFrom' => $o->effective_from->toDateString(),
            'effectiveTo' => $o->effective_to?->toDateString(),
            'notes' => $o->notes,
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'statuses' => $this->statuses(),
            'countries' => IsoCodes::countries(),
            'currencies' => IsoCodes::currencies(),
            'groups' => Modules::on(Module::Structure) ? EntityGroup::query()->orderBy('name')->get(['id', 'name', 'color']) : [],
            'canEditGroups' => request()->user()->can(Permission::EntitiesManage->value),
            'customFields' => CustomFields::definitions(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Entity $entity = null): array
    {
        $upper = fn (string $key) => $request->filled($key) ? mb_strtoupper(trim((string) $request->input($key))) : null;
        $request->merge([
            'code' => $upper('code'),
            'country' => $upper('country'),
            'functional_currency' => $upper('functional_currency'),
        ]);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:16', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique('entities', 'code')->ignore($entity?->id)],
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'legal_form' => ['nullable', 'string', 'max:64'],
            'country' => ['nullable', Rule::in(IsoCodes::countries())],
            'functional_currency' => ['required', Rule::in(IsoCodes::currencies())],
            'status' => ['required', Rule::enum(EntityStatus::class)],
            'registration_number' => ['nullable', 'string', 'max:64'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'vat_id' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:1000'],
            'incorporation_date' => ['nullable', 'date', 'before_or_equal:today'],
            'fiscal_year_start_month' => ['required', 'integer', 'between:1,12'],
            'expense_approval_threshold' => ['nullable', 'numeric', 'min:0', 'max:1000000000000'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'governing_law' => ['nullable', 'string', 'max:255'],
            'dispute_courts' => ['nullable', 'string', 'max:500'],
            'groups' => ['sometimes', 'array'],
            'groups.*' => ['integer', 'exists:entity_groups,id'],
            ...CustomFields::rules(),
        ]);
        // Notes are a log of their own now (EntityNoteController).
        $data['custom_fields'] = CustomFields::clean($data['custom_fields'] ?? null);

        // The approval limit is a finance control: only approvers set it.
        $canSetLimit = $entity !== null ? $request->user()?->can(Permission::FinanceApprove->value, $entity) : $request->user()?->can(Permission::FinanceApprove->value);
        if (! $canSetLimit) {
            unset($data['expense_approval_threshold']);
        } elseif ($entity !== null && (string) ($data['expense_approval_threshold'] ?? '') !== (string) ($entity->expense_approval_threshold !== null ? BigDecimal::of($entity->expense_approval_threshold)->strippedOfTrailingZeros() : '')) {
            activity('finance')->causedBy($request->user())->performedOn($entity)->event('approval_limit_changed')
                ->withProperties(['old' => $entity->expense_approval_threshold, 'new' => $data['expense_approval_threshold'] ?? null])->log('approval_limit_changed');
        }

        return $data;
    }

    /** @return list<array{value: string, label: string}> */
    private function statuses(): array
    {
        return array_map(fn (EntityStatus $s) => ['value' => $s->value, 'label' => $s->label()], EntityStatus::cases());
    }
}
