<?php

namespace App\Compliance;

use App\Enums\ComplianceRequirement;
use App\Enums\Permission;
use App\Http\Controllers\People\PersonDocumentController;
use App\Models\ComplianceRequest;
use App\Models\Entity;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\User;
use App\People\PeopleAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The Compliance tab of a company: each officer and beneficial owner, what
 * they must provide, and how far they are. Built only for users holding
 * compliance.view in the company (the caller checks).
 */
final class ComplianceReport
{
    public const OK = 'ok';

    public const PENDING = 'pending';

    public const EXPIRED = 'expired';

    public const MISSING = 'missing';

    /** Worst first: a person's overall status is their worst requirement. */
    private const ORDER = [self::MISSING, self::EXPIRED, self::PENDING, self::OK];

    public function __construct(private Parties $parties) {}

    /** @return array<string, mixed> */
    public function build(User $user, Entity $entity): array
    {
        $parties = $this->parties->of($entity->id);
        $persons = Person::query()->with('user:id,is_active,kind')->whereIn('id', array_map(fn (Party $p) => $p->personId, $parties))->get()->keyBy('id');
        $documents = PersonDocument::query()
            ->whereIn('person_id', $persons->keys())
            ->where(fn ($q) => $q->whereNull('entity_id')->orWhere('entity_id', $entity->id))
            ->with(['verifiedBy:id,name', 'entity:id,name', 'person'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()
            // Defence in depth: the same rule as every other document view.
            ->filter(fn (PersonDocument $d) => ComplianceAccess::canViewDocument($user, $d))
            ->groupBy('person_id');
        $lastRequests = ComplianceRequest::query()->where('entity_id', $entity->id)->whereIn('person_id', $persons->keys())
            ->selectRaw('person_id, max(created_at) as last_at')->groupBy('person_id')->pluck('last_at', 'person_id');
        // Chains through companies the viewer can't see are shown as "indirect".
        $visible = Entity::query()->accessibleBy($user, Permission::EntitiesView)->pluck('name', 'id');
        $canManage = ComplianceAccess::canManageCompany($user, $entity);

        $rows = [];
        foreach ($parties as $party) {
            $person = $persons->get($party->personId);
            if ($person === null) {
                continue;
            }
            /** @var Collection<int, PersonDocument> $docs */
            $docs = $documents->get($person->id, collect());
            $requirements = $this->requirements($party, $docs);
            $last = $lastRequests->get($person->id);

            $rows[] = [
                'person' => [
                    'id' => $person->id,
                    'name' => $person->displayName(),
                    'legalName' => $person->legal_name,
                    'canOpen' => PeopleAccess::can($user, $person, Permission::PeopleView),
                    'archived' => $person->archived_at !== null,
                ],
                'officerRoles' => array_map(fn ($o) => $o->title ?: $o->role->label(), $party->officers),
                'owner' => $party->isOwner ? [
                    'percent' => $party->sharePercent(),
                    'direct' => $party->chains === [[]],
                    'chains' => array_map(fn (array $chain) => $chain === [] ? [] : array_map(
                        fn (int $id) => $visible->get($id),
                        $chain,
                    ), $party->chains),
                ] : null,
                'status' => $this->worst(array_column($requirements, 'status')),
                'requirements' => $requirements,
                'documents' => $docs->map(fn (PersonDocument $d) => PersonDocumentController::row($user, $d))->values()->all(),
                'canRequest' => $canManage && $this->canBeAsked($person),
                'lastRequestedAt' => $last !== null ? CarbonImmutable::parse((string) $last)->toIso8601String() : null,
            ];
        }

        return [
            'threshold' => ComplianceSettings::uboThreshold(),
            'parties' => $rows,
            'canManage' => $canManage,
        ];
    }

    /**
     * What this party must provide, with the status of each.
     *
     * @param  Collection<int, PersonDocument>  $docs
     * @return list<array{key: string, label: string, status: string, documentIds: list<int>}>
     */
    public function requirements(Party $party, Collection $docs): array
    {
        $needed = [];
        if ($party->isOfficer()) {
            $needed = ComplianceSettings::requirementsFor(ComplianceSettings::OFFICER);
        }
        if ($party->isOwner) {
            foreach (ComplianceSettings::requirementsFor(ComplianceSettings::OWNER) as $r) {
                if (! in_array($r, $needed, true)) {
                    $needed[] = $r;
                }
            }
        }

        return array_map(fn (ComplianceRequirement $r) => $this->evaluate($r, $docs), $needed);
    }

    /**
     * @param  Collection<int, PersonDocument>  $docs
     * @return array{key: string, label: string, status: string, documentIds: list<int>}
     */
    private function evaluate(ComplianceRequirement $requirement, Collection $docs): array
    {
        $today = CarbonImmutable::today();
        $maxAge = ComplianceSettings::maxAgeMonths($requirement);
        $matching = $docs->filter(fn (PersonDocument $d) => in_array($d->type, $requirement->documentTypes(), true));
        $current = $matching->filter(function (PersonDocument $d) use ($today, $maxAge) {
            if ($d->isExpired($today)) {
                return false;
            }
            $from = $d->issued_on ?? $d->created_at->startOfDay();

            return $maxAge === null || $from->addMonths($maxAge)->gte($today);
        });

        $status = match (true) {
            $current->contains(fn (PersonDocument $d) => $d->verified_at !== null) => self::OK,
            $current->isNotEmpty() => self::PENDING,
            $matching->isNotEmpty() => self::EXPIRED,
            default => self::MISSING,
        };

        return [
            'key' => $requirement->value,
            'label' => $requirement->label(),
            'status' => $status,
            'documentIds' => array_values($matching->pluck('id')->map(fn ($v) => (int) $v)->all()),
        ];
    }

    /** @param list<string> $statuses */
    public function worst(array $statuses): string
    {
        foreach (self::ORDER as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }

        return self::OK;
    }

    /** A request goes to the person's own login: active, human, not archived. */
    public function canBeAsked(Person $person): bool
    {
        $user = $person->user;

        return $person->archived_at === null && $user !== null && $user->is_active && ! $user->isIntegration();
    }
}
