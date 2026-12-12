<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

/**
 * Where a pledge stands: what was promised and what has been received.
 */
final class PledgeBalance
{
    public int $remainingCents {
        get => $this->pledgedCents - $this->receivedCents;
    }

    public bool $isFulfilled {
        get => $this->remainingCents <= 0;
    }

    public function __construct(
        public readonly int $pledgeId,
        public readonly string $currency,
        public readonly int $pledgedCents,
        public readonly int $receivedCents,
    ) {}
}
