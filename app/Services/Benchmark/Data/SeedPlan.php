<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Data;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * What the benchmark seeds: how many constituents and gifts, over how many
 * years ending on what day, and from which seed. The same plan seeds the
 * same records.
 */
final readonly class SeedPlan
{
    /**
     * @param  int  $constituents  People and organizations, about three in five of whom give.
     * @param  int  $gifts  Gifts in the ledger. Reversals are recorded beside them.
     * @param  int  $years  How far back the giving goes.
     * @param  int  $seed  The seed every random choice follows.
     * @param  CarbonImmutable  $asOf  The last day of giving, normally today.
     * @param  int  $chunk  How many constituents are written at a time.
     */
    public function __construct(
        public int $constituents,
        public int $gifts,
        public int $years,
        public int $seed,
        public CarbonImmutable $asOf,
        public int $chunk = 2_000,
    ) {
        if ($constituents < 1 || $gifts < 1) {
            throw new InvalidArgumentException('Seed at least one constituent and one gift.');
        }

        if ($years < 1 || $years > 30) {
            throw new InvalidArgumentException('Seed between 1 and 30 years of giving.');
        }

        if ($chunk < 1) {
            throw new InvalidArgumentException('Write at least one constituent at a time.');
        }
    }
}
