<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * What the assistant has used in a month, for the whole organization.
 */
final readonly class MonthlyUse
{
    /**
     * @param  int  $costMicros  The estimate, in millionths of a US dollar, of the requests a price was known for.
     * @param  int  $unpriced  Requests no price was known for.
     * @param  int|null  $limitCents  The most the organization lets it spend in a month.
     */
    public function __construct(
        public int $requests,
        public int $tokens,
        public int $costMicros,
        public int $unpriced,
        public ?int $limitCents,
    ) {}

    /**
     * The estimate in whole cents, rounded up, so that what was used never
     * reads as nothing.
     */
    public function costCents(): int
    {
        return intdiv($this->costMicros + TokenPrice::MICROS_PER_CENT - 1, TokenPrice::MICROS_PER_CENT);
    }

    public function isPriced(): bool
    {
        return $this->unpriced === 0;
    }

    public function hasReachedLimit(): bool
    {
        return $this->limitCents !== null && $this->costMicros >= $this->limitCents * TokenPrice::MICROS_PER_CENT;
    }

    /**
     * How much of the limit is used, from 0 to 100, or null without one.
     */
    public function percent(): ?int
    {
        if ($this->limitCents === null) {
            return null;
        }

        return $this->limitCents === 0 ? 100 : min(100, intdiv($this->costMicros * 100, $this->limitCents * TokenPrice::MICROS_PER_CENT));
    }

    /**
     * What is left of the limit, in cents.
     */
    public function leftCents(): ?int
    {
        return $this->limitCents === null ? null : max(0, $this->limitCents - $this->costCents());
    }
}
