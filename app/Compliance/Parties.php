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

    /** Example chains kept per person (for display); the share counts them all. */
    public const MAX_CHAINS = 5;

    /** @var array<string, array<int, array<int, array{share: BigRational, direct: BigRational, chains: list<list<int>>}>>> */
    private array $shares = [];

    /** @var array<string, array<int, list<int>>> */
    private array $companiesOf = [];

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

        $threshold = BigRational::of(ComplianceSettings::uboThreshold())->dividedBy(100);
        foreach ($this->sharesOf($day, $entityId) as $personId => $found) {
            if ($found['share']->isGreaterThanOrEqualTo($threshold)) {
                $p = $party($personId);
                $p->isOwner = true;
                $p->share = $found['share'];
                $p->directShare = $found['direct'];
                $p->chains = $found['chains'];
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
        if (isset($this->companiesOf[$day][$personId])) {
            return $this->companiesOf[$day][$personId];
        }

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

        return $this->companiesOf[$day][$personId] = array_values(array_unique($ids));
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
     * Every person's effective share of a company, with a few example chains.
     * Memoised per company (the graph is acyclic), so diamonds of holdings
     * cost one pass per company, not one per path.
     *
     * @param  array<int, true>  $visiting  backstop against cycles
     * @return array<int, array{share: BigRational, direct: BigRational, chains: list<list<int>>}>
     */
    private function sharesOf(string $day, int $entityId, array $visiting = []): array
    {
        if (isset($this->shares[$day][$entityId])) {
            return $this->shares[$day][$entityId];
        }
        if (isset($visiting[$entityId]) || count($visiting) > self::MAX_DEPTH) {
            return [];
        }
        $visiting[$entityId] = true;

        $result = [];
        foreach ($this->holdersOn($day)[$entityId] ?? [] as $holder) {
            $part = BigRational::of($holder['units'])->dividedBy(SaveOwnership::FULL);
            if ($holder['person'] !== null) {
                $this->add($result, $holder['person'], $part, $part, []);
            } elseif ($holder['entity'] !== null) {
                foreach ($this->sharesOf($day, $holder['entity'], $visiting) as $personId => $above) {
                    $chains = array_map(fn (array $chain) => [...$chain, $holder['entity']], $above['chains']);
                    $this->add($result, $personId, $above['share']->multipliedBy($part), BigRational::zero(), $chains);
                }
            }
        }

        return $this->shares[$day][$entityId] = $result;
    }

    /**
     * @param  array<int, array{share: BigRational, direct: BigRational, chains: list<list<int>>}>  $result
     * @param  list<list<int>>  $chains
     */
    private function add(array &$result, int $personId, BigRational $share, BigRational $direct, array $chains): void
    {
        $entry = $result[$personId] ?? ['share' => BigRational::zero(), 'direct' => BigRational::zero(), 'chains' => []];
        $entry['share'] = $entry['share']->plus($share);
        $entry['direct'] = $entry['direct']->plus($direct);
        $entry['chains'] = array_slice([...$entry['chains'], ...($chains === [] ? [[]] : $chains)], 0, self::MAX_CHAINS);
        $result[$personId] = $entry;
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
