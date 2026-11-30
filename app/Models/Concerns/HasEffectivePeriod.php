<?php

namespace App\Models\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Rows valid over [effective_from, effective_to], with effective_to NULL
 * meaning "open-ended". Both ends are inclusive dates.
 */
trait HasEffectivePeriod
{
    /** @param Builder<static> $query */
    public function scopeActiveOn(Builder $query, DateTimeInterface|string|null $date = null): void
    {
        $day = $date instanceof DateTimeInterface ? $date->format('Y-m-d') : ($date ?? now()->toDateString());

        $query->whereDate($this->qualifyColumn('effective_from'), '<=', $day)
            ->where(fn (Builder $q) => $q
                ->whereNull($this->qualifyColumn('effective_to'))
                ->orWhereDate($this->qualifyColumn('effective_to'), '>=', $day));
    }

    public function isActiveOn(?DateTimeInterface $date = null): bool
    {
        $day = ($date ?? now())->format('Y-m-d');

        return $this->effective_from->format('Y-m-d') <= $day
            && ($this->effective_to === null || $this->effective_to->format('Y-m-d') >= $day);
    }
}
