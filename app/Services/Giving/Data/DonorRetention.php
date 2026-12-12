<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

/**
 * How many of one year's donors gave again the next year.
 */
final class DonorRetention
{
    /**
     * Donors who gave last year and have not given this year.
     */
    public int $lapsedDonors {
        get => $this->previousDonors - $this->retainedDonors;
    }

    /**
     * Donors who gave this year and in some earlier year, but not last year.
     */
    public int $reactivatedDonors {
        get => $this->currentDonors - $this->retainedDonors - $this->newDonors;
    }

    /**
     * The share of last year's donors who gave again, from 0 to 1. Null when
     * nobody gave last year.
     */
    public ?float $rate {
        get => $this->previousDonors === 0 ? null : $this->retainedDonors / $this->previousDonors;
    }

    public function __construct(
        public readonly int $year,
        public readonly int $previousDonors,
        public readonly int $currentDonors,
        public readonly int $retainedDonors,
        public readonly int $newDonors,
    ) {}
}
