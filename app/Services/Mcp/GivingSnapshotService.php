<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Campaign;
use App\Models\Fund;
use App\Services\Giving\Data\DonorRetention;
use App\Services\Giving\Data\FundRevenue;
use App\Services\Giving\Data\Period;
use App\Services\Giving\DonorRetentionService;
use App\Services\Giving\RevenueService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What an organization raised in a period, from the giving services, beside
 * the same dates a year earlier (RFC 003, section 2).
 */
final class GivingSnapshotService
{
    public function __construct(
        private readonly RevenueService $revenue,
        private readonly DonorRetentionService $retention,
    ) {}

    /**
     * The same dates, a year earlier.
     */
    public function yearEarlier(Period $period): Period
    {
        return Period::between(
            CarbonImmutable::parse((string) $period->from)->subYear(),
            CarbonImmutable::parse((string) $period->to)->subYear(),
        );
    }

    /**
     * @return Collection<string, int> Revenue keyed by currency.
     */
    public function revenue(Period $period): Collection
    {
        return $this->revenue->total($period);
    }

    public function giftCount(Period $period): int
    {
        return $this->revenue->giftCount($period);
    }

    /**
     * Donors who gave in the period, measured against the same dates a
     * year earlier.
     */
    public function donors(Period $period): DonorRetention
    {
        return $this->retention->between($this->yearEarlier($period), $period);
    }

    /**
     * Revenue by fund, largest first, with each fund's name.
     *
     * @return Collection<int, array{fund: Fund|null, revenue: FundRevenue}>
     */
    public function byFund(Period $period): Collection
    {
        $rows = $this->revenue->byFund($period);
        $funds = Fund::query()->whereKey($rows->map(fn (FundRevenue $row): int => $row->fundId)->unique()->all())->get()->keyBy('id');

        return $rows
            ->sortByDesc(fn (FundRevenue $row): int => $row->revenueCents)
            ->map(fn (FundRevenue $row): array => ['fund' => $funds->get($row->fundId), 'revenue' => $row])
            ->values();
    }

    /**
     * What each top-level campaign raised in the period, with its appeals,
     * keyed by currency. Campaigns that raised nothing are left out.
     *
     * @return Collection<int, array{campaign: Campaign, raised: Collection<string, int>}>
     */
    public function byCampaign(Period $period): Collection
    {
        $raised = $this->revenue->byCampaign($period);

        return Campaign::query()
            ->whereNull('parent_id')
            ->whereKey($raised->keys()->all())
            ->get()
            ->map(fn (Campaign $campaign): array => ['campaign' => $campaign, 'raised' => $raised->get($campaign->id, new Collection)])
            ->sortBy([
                fn (array $a, array $b): int => $b['raised']->sum() <=> $a['raised']->sum(),
                fn (array $a, array $b): int => $a['campaign']->name <=> $b['campaign']->name,
            ])
            ->values()
            ->toBase();
    }
}
