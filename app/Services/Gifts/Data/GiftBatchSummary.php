<?php

declare(strict_types=1);

namespace App\Services\Gifts\Data;

use Carbon\CarbonImmutable;

/**
 * Where a batch stands against its control totals.
 *
 * A difference is what was entered less what was expected: negative while
 * gifts are still to be keyed, positive when more was keyed than the tally
 * sheet lists.
 */
final class GiftBatchSummary
{
    /**
     * Entered less expected, or null when no count is expected.
     */
    public ?int $countDifference {
        get => $this->expectedCount === null ? null : $this->count - $this->expectedCount;
    }

    /**
     * Entered less expected, in cents, or null when no total is expected.
     */
    public ?int $totalDifferenceCents {
        get => $this->expectedTotalCents === null ? null : $this->totalCents - $this->expectedTotalCents;
    }

    public bool $hasControlTotals {
        get => $this->expectedCount !== null || $this->expectedTotalCents !== null;
    }

    /**
     * Whether every control total that was set is met.
     */
    public bool $isBalanced {
        get => $this->hasControlTotals
            && ($this->countDifference ?? 0) === 0
            && ($this->totalDifferenceCents ?? 0) === 0;
    }

    public bool $hasVariance {
        get => $this->hasControlTotals && ! $this->isBalanced;
    }

    /**
     * @param  list<FundSubtotal>  $funds  What the batch designates to each fund, largest first.
     * @param  list<int>  $duplicateGiftIds  Gifts whose donor and check number repeat within the batch.
     * @param  CarbonImmutable|null  $lastSavedAt  When a gift in the batch was last written.
     */
    public function __construct(
        public readonly string $currency,
        public readonly int $count,
        public readonly int $totalCents,
        public readonly ?int $expectedCount,
        public readonly ?int $expectedTotalCents,
        public readonly array $funds,
        public readonly array $duplicateGiftIds,
        public readonly ?CarbonImmutable $lastSavedAt,
    ) {}
}
