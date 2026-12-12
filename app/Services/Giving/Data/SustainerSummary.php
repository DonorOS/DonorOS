<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

/**
 * The active monthly recurring plans in one currency.
 */
final readonly class SustainerSummary
{
    public function __construct(
        public string $currency,
        public int $count,
        public int $monthlyCents,
    ) {}
}
