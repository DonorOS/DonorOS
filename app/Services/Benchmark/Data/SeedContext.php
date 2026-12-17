<?php

declare(strict_types=1);

namespace App\Services\Benchmark\Data;

/**
 * What the database already holds that the synthetic records refer to: the
 * staff, the funds and campaigns, the currency, and the first free id of
 * each table the benchmark writes.
 */
final readonly class SeedContext
{
    /**
     * @param  array<string, int>  $firstIds  The first id to use, by table.
     * @param  non-empty-list<int>  $userIds  Active staff who write notes and take tasks.
     * @param  int  $defaultFundId  The fund most gifts go to.
     * @param  list<int>  $otherFundIds  Funds a gift may name instead.
     * @param  array<int, non-empty-list<int>>  $campaignsByYear  Campaigns a gift may name, by calendar year.
     * @param  int  $firstReceiptNumber  The number the first receipt takes.
     */
    public function __construct(
        public array $firstIds,
        public array $userIds,
        public int $defaultFundId,
        public array $otherFundIds,
        public array $campaignsByYear,
        public string $currency,
        public int $firstReceiptNumber,
    ) {}
}
