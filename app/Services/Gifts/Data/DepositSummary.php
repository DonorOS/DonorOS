<?php

declare(strict_types=1);

namespace App\Services\Gifts\Data;

use Carbon\CarbonImmutable;

/**
 * A batch as a deposit: every item, and the total to each fund.
 */
final readonly class DepositSummary
{
    /**
     * @param  list<DepositLine>  $lines  In check-number order, then by donor.
     * @param  list<FundSubtotal>  $funds
     */
    public function __construct(
        public int $batchId,
        public string $batchName,
        public string $status,
        public ?CarbonImmutable $depositDate,
        public string $currency,
        public int $count,
        public int $totalCents,
        public array $lines,
        public array $funds,
    ) {}
}
