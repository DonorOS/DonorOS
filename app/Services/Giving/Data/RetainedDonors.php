<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

/**
 * How many of one period's donors gave again in the next: the part of
 * `DonorRetention` that needs only those two periods.
 */
final readonly class RetainedDonors
{
    public function __construct(
        public int $previousDonors,
        public int $retainedDonors,
    ) {}
}
