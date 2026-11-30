<?php

namespace App\Actions\Holding;

use App\Models\Entity;
use App\Models\EntityOwnership;
use App\Support\Holding\HoldingLock;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create or update a shareholding, enforcing the holding's invariants:
 *
 * - the owner is exactly one entity or one person, never the entity itself;
 * - ownership between entities never forms a cycle (A owns B owns A);
 * - on any date, the shares of one entity add up to at most 100%.
 */
final class SaveOwnership
{
    public const FULL = 1_000_000; // 100% in ten-thousandths of a percent

    /**
     * @param  array<string, mixed>  $data  validated input: owner_entity_id|owner_person_id, percentage,
     *                                      share_class, shares, effective_from, effective_to, notes
     */
    public function handle(Entity $entity, array $data, ?EntityOwnership $ownership = null): EntityOwnership
    {
        $ownerEntityId = isset($data['owner_entity_id']) ? (int) $data['owner_entity_id'] : null;
        $ownerPersonId = isset($data['owner_person_id']) ? (int) $data['owner_person_id'] : null;

        if (($ownerEntityId === null) === ($ownerPersonId === null)) {
            throw ValidationException::withMessages(['owner' => __('Choose exactly one owner: an entity or a person.')]);
        }

        if ($ownerEntityId === $entity->id) {
            throw ValidationException::withMessages(['owner_entity_id' => __('An entity cannot own itself.')]);
        }

        // Exact decimal → ten-thousandths of a percent (half up beyond 4 places).
        try {
            $exact = BigDecimal::of(trim((string) $data['percentage']))->toScale(4, RoundingMode::HalfUp);
            $units = $exact->withPointMovedRight(4)->toInt();
        } catch (MathException) {
            throw ValidationException::withMessages(['percentage' => __('The share must be more than 0% and at most 100%.')]);
        }
        $percentage = (string) $exact;

        if ($units <= 0 || $units > self::FULL) {
            throw ValidationException::withMessages(['percentage' => __('The share must be more than 0% and at most 100%.')]);
        }

        $from = CarbonImmutable::parse($data['effective_from'])->startOfDay();
        $to = filled($data['effective_to'] ?? null) ? CarbonImmutable::parse($data['effective_to'])->startOfDay() : null;

        if ($to !== null && $to->lt($from)) {
            throw ValidationException::withMessages(['effective_to' => __('The end date must be on or after the start date.')]);
        }

        return DB::transaction(function () use ($entity, $data, $ownership, $ownerEntityId, $ownerPersonId, $percentage, $units, $from, $to) {
            // One holding-wide lock: the cycle check reads edges across all
            // entities, so concurrent saves anywhere must be serialised.
            HoldingLock::acquire();

            if ($ownerEntityId !== null && $this->wouldCreateCycle($entity->id, $ownerEntityId, $ownership?->id)) {
                throw ValidationException::withMessages(['owner_entity_id' => __('This would make the ownership circular.')]);
            }

            $this->assertTotalWithinLimit($entity, $units, $from, $to, $ownership?->id);

            $ownership ??= new EntityOwnership(['entity_id' => $entity->id]);
            $ownership->fill([
                'owner_entity_id' => $ownerEntityId,
                'owner_person_id' => $ownerPersonId,
                'percentage' => $percentage,
                'share_class' => $data['share_class'] ?? null,
                'shares' => $data['shares'] ?? null,
                'effective_from' => $from->toDateString(),
                'effective_to' => $to?->toDateString(),
                'notes' => $data['notes'] ?? null,
            ])->save();

            return $ownership;
        });
    }

    /**
     * True when $ownerId already (transitively) is owned by $entityId — then
     * "$ownerId owns $entityId" closes a loop. Considers all periods.
     */
    private function wouldCreateCycle(int $entityId, int $ownerId, ?int $ignoreId): bool
    {
        $edges = EntityOwnership::query()
            ->whereNotNull('owner_entity_id')
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get(['entity_id', 'owner_entity_id'])
            ->groupBy('entity_id')
            ->map(fn ($rows) => $rows->pluck('owner_entity_id')->all());

        $queue = [$ownerId];
        $seen = [];

        while ($queue !== []) {
            $current = array_shift($queue);

            if ($current === $entityId) {
                return true;
            }

            if (isset($seen[$current])) {
                continue;
            }

            $seen[$current] = true;
            array_push($queue, ...($edges[$current] ?? []));
        }

        return false;
    }

    private function assertTotalWithinLimit(Entity $entity, int $units, CarbonImmutable $from, ?CarbonImmutable $to, ?int $ignoreId): void
    {
        $others = EntityOwnership::query()
            ->where('entity_id', $entity->id)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->whereDate('effective_from', '<=', ($to ?? CarbonImmutable::create(9999, 12, 31))->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
            ->get();

        // The total only changes where some row starts, so checking each
        // start date inside the new period covers every day of it.
        $checkpoints = $others->map(fn (EntityOwnership $o) => $o->effective_from)
            ->filter(fn (CarbonImmutable $d) => $d->gt($from))
            ->push($from)
            ->unique(fn (CarbonImmutable $d) => $d->toDateString());

        foreach ($checkpoints as $day) {
            $total = $units + $others
                ->filter(fn (EntityOwnership $o) => $o->isActiveOn($day))
                ->sum(fn (EntityOwnership $o) => $o->units());

            if ($total > self::FULL) {
                throw ValidationException::withMessages([
                    'percentage' => __('On :date the shares would add up to :total%, more than 100%.', [
                        'date' => $day->toDateString(),
                        'total' => (string) BigDecimal::ofUnscaledValue($total, 4)->strippedOfTrailingZeros(),
                    ]),
                ]);
            }
        }
    }
}
