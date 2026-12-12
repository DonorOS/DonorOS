<?php

declare(strict_types=1);

namespace App\Services\Dashboard\Data;

/**
 * The headline figures on the Home page, in the organization's base currency.
 */
final readonly class HomeKpis
{
    /**
     * @param  int  $raisedCents  Hard-credited revenue in the fiscal year so far.
     * @param  int|null  $goalCents  The annual goal, or null when none is set.
     * @param  int|null  $goalPercent  Revenue as a whole percentage of the goal, or null when there is no goal.
     * @param  int|null  $retentionPercent  The share of last fiscal year's donors who have given again, as a whole percentage, or null when there were none.
     */
    public function __construct(
        public string $currency,
        public string $yearLabel,
        public int $raisedCents,
        public ?int $goalCents,
        public ?int $goalPercent,
        public ?int $retentionPercent,
        public int $retainedDonors,
        public int $previousDonors,
        public int $sustainerCount,
        public int $sustainerMonthlyCents,
        public int $unacknowledgedCount,
    ) {}
}
