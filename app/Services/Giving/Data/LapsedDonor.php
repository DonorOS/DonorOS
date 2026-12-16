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

    /**
     * A row of `LybuntService::lapsedQuery()` as a lapsed donor.
     */
    public static function fromRow(object $row): self
    {
        $row = (array) $row;

        return new self(
            constituentId: (int) $row['donor_id'],
            currency: (string) $row['currency'],
            previousCents: (int) $row['cents'],
            lastGiftOn: CarbonImmutable::parse(substr((string) $row['last_gift_on'], 0, 10)),
        );
    }
}
