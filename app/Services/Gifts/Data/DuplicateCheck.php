<?php

declare(strict_types=1);

namespace App\Services\Gifts\Data;

use Carbon\CarbonImmutable;

/**
 * An earlier gift with the same donor and check number as the one being
 * keyed. It is a warning for the person at the keyboard, never a refusal.
 */
final readonly class DuplicateCheck
{
    public function __construct(
        public int $giftId,
        public string $checkNumber,
        public CarbonImmutable $giftDate,
        public int $amountCents,
        public string $currency,
        public bool $inSameBatch,
    ) {}
}
