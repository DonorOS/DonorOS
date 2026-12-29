<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * What a provider charges for a million tokens, in cents of a US dollar,
 * and what a request is estimated to cost by it.
 *
 * It is an estimate of someone else's bill, and no amount in the ledger.
 * One request can cost far less than a cent, so the estimate is a whole
 * number of millionths of a dollar. Writing to a provider's cache costs a
 * quarter more than reading a token fresh.
 */
final readonly class TokenPrice
{
    /**
     * Millionths of a dollar in a cent.
     */
    public const int MICROS_PER_CENT = 10_000;

    public function __construct(
        public int $inputCents,
        public int $outputCents,
        public int $cacheReadCents,
    ) {}

    /**
     * The estimate for a request, in millionths of a dollar, rounded up.
     */
    public function estimate(TokenUsage $usage): int
    {
        $quarterCents = 4 * $usage->input * $this->inputCents
            + 5 * $usage->cacheWrite * $this->inputCents
            + 4 * $usage->cacheRead * $this->cacheReadCents
            + 4 * $usage->output * $this->outputCents;

        // A quarter of a cent for a million tokens is 1/400 of a millionth
        // of a dollar for one.
        return intdiv($quarterCents + 399, 400);
    }
}
