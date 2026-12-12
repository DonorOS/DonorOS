<?php

declare(strict_types=1);

namespace App\Services\Gifts\Data;

/**
 * What a batch designates to one fund.
 */
final readonly class FundSubtotal
{
    public function __construct(
        public string $fundName,
        public int $giftCount,
        public int $totalCents,
    ) {}
}
