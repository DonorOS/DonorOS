<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

/**
 * Revenue designated to one fund in one currency.
 */
final readonly class FundRevenue
{
    public function __construct(
        public int $fundId,
        public string $currency,
        public int $revenueCents,
    ) {}
}
