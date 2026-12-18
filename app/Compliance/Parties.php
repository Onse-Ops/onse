<?php

namespace App\Compliance;

use App\Actions\Holding\SaveOwnership;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use Brick\Math\BigRational;
use Carbon\CarbonImmutable;

/**
 * Who a company must know on a date: its officers, and every person who
 * holds at least the beneficial-owner threshold of it, directly or through
 * other companies (shares multiply along a chain and add up across chains).
 *
 * Reads every company, whoever asks: callers decide what to show.
 * Request-scoped (bound with `scoped`), so the holdings load once per date.
 */
final class Parties
{
    /** Ownership chains are acyclic (SaveOwnership); this is only a backstop. */
    private const MAX_DEPTH = 25;

    /** @var array<string, array<int, list<array{entity: int|null, person: int|null, units: int}>>> date => owned entity => holders */
    private array $holders = [];

    /** @var array<string, array<int, list<Party>>> date => entity => parties */
    private array $memo = [];

    /**
     * Officers and beneficial owners, officers first, then by share.
     *
     * @return list<Party>
     */
    public function of(int $entityId, ?CarbonImmutable $date = null): array
    {
        $date ??= CarbonImmutable::today();
        $day = $date->toDateString();
        if (isset($this->memo[$day][$entityId])) {
            return $this->memo[$day][$entityId];
        }

        /** @var array<int, Party> $parties */
        $parties = [];
        $party = function (int $personId) use (&$parties): Party {
            return $parties[$personId] ??= new Party($personId);
        };

        $officers = EntityOfficer::query()->activeOn($date)->where('entity_id', $entityId)->orderBy('effective_from')->get();
        foreach ($officers as $officer) {
            $party($officer->person_id)->officers[] = $officer;
        }

        /** @var array<int, Party> $owners */
        $owners = [];
        $this->walk($day, $entityId, $entityId, BigRational::one(), [], $owners);
        $threshold = BigRational::of(ComplianceSettings::uboThreshold())->dividedBy(100);
        foreach ($owners as $personId => $found) {
            if ($found->share->isGreaterThanOrEqualTo($threshold)) {
                $p = $party($personId);
                $p->isOwner = true;
                $p->share = $found->share;
                $p->directShare = $found->directShare;
                $p->chains = $found->chains;
            }
        }

        $list = array_values($parties);
        usort($list, fn (Party $a, Party $b) => [$b->isOfficer(), $b->share->toFloat(), $a->personId] <=> [$a->isOfficer(), $a->share->toFloat(), $b->personId]);

        return $this->memo[$day][$entityId] = $list;
    }

    /**
     * Companies where the person is an officer or a beneficial owner.
     *
     * @return list<int>
     */
    public function entityIdsOf(int $personId, ?CarbonImmutable $date = null): array
    {
        $date ??= CarbonImmutable::today();
        $day = $date->toDateString();

        $ids = EntityOfficer::query()->activeOn($date)->where('person_id', $personId)->pluck('entity_id')->map(fn ($v) => (int) $v)->all();

        // Companies below the person's holdings, then keep those where the
        // effective share reaches the threshold.
        $below = [];
        foreach ($this->holdersOn($day) as $owned => $holders) {
            foreach ($holders as $h) {
                if ($h['entity'] !== null) {
                    $below[$h['entity']][] = $owned;
                }
            }
        }
        $queue = [];
        foreach ($this->holdersOn($day) as $owned => $holders) {
            foreach ($holders as $h) {
                if ($h['person'] === $personId) {
                    $queue[] = $owned;
                }
            }
        }
        $seen = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach ($below[$id] ?? [] as $next) {
                $queue[] = $next;
            }
        }
        foreach (array_keys($seen) as $candidate) {
            foreach ($this->of($candidate, $date) as $p) {
                if ($p->personId === $personId && $p->isOwner) {
                    $ids[] = $candidate;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public function isParty(int $personId, int $entityId, ?CarbonImmutable $date = null): bool
    {
        foreach ($this->of($entityId, $date) as $p) {
            if ($p->personId === $personId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $chain  companies from the holder's side down to $entityId (exclusive)
     * @param  array<int, Party>  $owners
     */
    private function walk(string $day, int $target, int $entityId, BigRational $factor, array $chain, array &$owners): void
    {
        if (count($chain) > self::MAX_DEPTH) {
            return;
        }

        foreach ($this->holdersOn($day)[$entityId] ?? [] as $holder) {
            $share = $factor->multipliedBy(BigRational::of($holder['units'])->dividedBy(SaveOwnership::FULL));
            if ($holder['person'] !== null) {
                $owner = $owners[$holder['person']] ??= new Party($holder['person']);
                $owner->share = $owner->share->plus($share);
                if ($chain === []) {
                    $owner->directShare = $owner->directShare->plus($share);
                }
                $owner->chains[] = $chain;
            } elseif ($holder['entity'] !== null && $holder['entity'] !== $target && ! in_array($holder['entity'], $chain, true)) {
                $this->walk($day, $target, $holder['entity'], $share, [$holder['entity'], ...$chain], $owners);
            }
        }
    }

    /** @return array<int, list<array{entity: int|null, person: int|null, units: int}>> */
    private function holdersOn(string $day): array
    {
        if (! isset($this->holders[$day])) {
            $map = [];
            EntityOwnership::query()->activeOn($day)
                ->get(['entity_id', 'owner_entity_id', 'owner_person_id', 'percentage'])
                ->each(function (EntityOwnership $o) use (&$map) {
                    $map[$o->entity_id][] = ['entity' => $o->owner_entity_id, 'person' => $o->owner_person_id, 'units' => $o->units()];
                });
            $this->holders[$day] = $map;
        }

        return $this->holders[$day];
    }
}
