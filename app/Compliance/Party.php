<?php

namespace App\Compliance;

use App\Models\EntityOfficer;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;

/**
 * One person a company must know: an officer, a beneficial owner, or both.
 */
final class Party
{
    /** @var list<EntityOfficer> */
    public array $officers = [];

    /** Effective share of the company, through every chain of holdings. */
    public BigRational $share;

    /** Held in the person's own name. */
    public BigRational $directShare;

    /**
     * Companies between the person and this company, one list per chain,
     * from the person's side ([] = held directly). At most
     * Parties::MAX_CHAINS examples; the share counts every chain.
     *
     * @var list<list<int>>
     */
    public array $chains = [];

    public bool $isOwner = false;

    public function __construct(public readonly int $personId)
    {
        $this->share = BigRational::zero();
        $this->directShare = BigRational::zero();
    }

    public function isOfficer(): bool
    {
        return $this->officers !== [];
    }

    /** "12.50" — two decimals, rounded half up. */
    public function sharePercent(): string
    {
        return (string) $this->share->multipliedBy(100)->toScale(2, RoundingMode::HalfUp);
    }
}
