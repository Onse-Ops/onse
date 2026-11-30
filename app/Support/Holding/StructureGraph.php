<?php

namespace App\Support\Holding;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\EntityOwnership;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Nodes and edges of the ownership structure on one date, limited to the
 * entities the viewer may see. Person owners appear by name only.
 */
final class StructureGraph
{
    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    public static function build(User $user, CarbonImmutable $date, bool $includePersons = true): array
    {
        $entities = Entity::query()->accessibleBy($user, Permission::EntitiesView)->orderBy('code')->get()->keyBy('id');

        $ownerships = EntityOwnership::query()
            ->activeOn($date)
            ->whereIn('entity_id', $entities->keys())
            ->with('ownerPerson:id,legal_name,preferred_name')
            ->get()
            // Hide edges from entities the viewer cannot see.
            ->filter(fn (EntityOwnership $o) => $o->owner_entity_id === null || $entities->has($o->owner_entity_id))
            ->filter(fn (EntityOwnership $o) => $includePersons || $o->owner_entity_id !== null);

        $nodes = $entities->map(fn (Entity $e) => [
            'id' => 'e'.$e->id,
            'kind' => 'entity',
            'entityId' => $e->id,
            'code' => $e->code,
            'name' => $e->name,
            'country' => $e->country,
            'status' => $e->status->value,
        ])->values();

        $persons = $ownerships->whereNotNull('owner_person_id')
            ->unique('owner_person_id')
            ->map(fn (EntityOwnership $o) => [
                'id' => 'p'.$o->owner_person_id,
                'kind' => 'person',
                'personId' => $o->owner_person_id,
                'name' => $o->ownerPerson?->displayName(),
            ])->values();

        $edges = $ownerships->map(fn (EntityOwnership $o) => [
            'id' => 'o'.$o->id,
            'source' => $o->owner_entity_id !== null ? 'e'.$o->owner_entity_id : 'p'.$o->owner_person_id,
            'target' => 'e'.$o->entity_id,
            'percentage' => (float) $o->percentage,
            'shareClass' => $o->share_class,
        ])->values();

        return [
            'nodes' => [...$nodes->all(), ...$persons->all()],
            'edges' => array_values($edges->all()),
        ];
    }
}
