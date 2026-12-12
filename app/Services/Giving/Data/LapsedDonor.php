<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

use Carbon\CarbonImmutable;

/**
 * A donor who gave in the earlier period and has not given in the later one.
 */
final readonly class LapsedDonor
{
    public function __construct(
        public int $constituentId,
        public string $currency,
        public int $previousCents,
        public CarbonImmutable $lastGiftOn,
    ) {}
}
