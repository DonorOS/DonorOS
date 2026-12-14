<?php

declare(strict_types=1);

namespace App\Services\Giving;

use App\Enums\GiftStatus;
use App\Models\Campaign;
use App\Models\Gift;
use App\Models\GiftDesignation;
use App\Services\Giving\Data\FundRevenue;
use App\Services\Giving\Data\Period;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Organization revenue from the ledger.
 *
 * Revenue is read from gift amounts, and fund and campaign totals from
 * designation amounts, over posted entries only. Soft credits are never
 * joined here: they are recognition, and joining them would repeat each gift
 * once per credit. Archived funds, campaigns, and donors stay in every total.
 */
final class RevenueService
{
    /**
     * Revenue for the period, keyed by currency. Reversals are negative, so
     * they net out without special handling.
     *
     * @return Collection<string, int>
     */
    public function total(Period $period): Collection
    {
        $query = Gift::query()->posted();

        return $period->constrain($query, 'gift_date')
            ->toBase()
            ->selectRaw('currency, sum(amount_cents) as cents')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->mapWithKeys(fn (stdClass $row): array => [(string) $row->currency => (int) $row->cents]);
    }

    /**
     * Revenue by fund for the period. Because designations total their gift,
     * the rows add up to the revenue total.
     *
     * @return Collection<int, FundRevenue>
     */
    public function byFund(Period $period): Collection
    {
        $query = GiftDesignation::query()
            ->join('gifts', 'gifts.id', '=', 'gift_designations.gift_id')
            ->where('gifts.status', GiftStatus::Posted);

        return $period->constrain($query, 'gifts.gift_date')
            ->toBase()
            ->selectRaw('gift_designations.fund_id, gifts.currency, sum(gift_designations.amount_cents) as cents')
            ->groupBy('gift_designations.fund_id', 'gifts.currency')
            ->orderBy('gift_designations.fund_id')
            ->orderBy('gifts.currency')
            ->get()
            ->map(fn (stdClass $row): FundRevenue => new FundRevenue((int) $row->fund_id, (string) $row->currency, (int) $row->cents));
    }

    /**
     * What a campaign raised, including its appeals at every level, keyed by
     * currency.
     *
     * @return Collection<string, int>
     */
    public function forCampaign(Campaign $campaign, ?Period $period = null): Collection
    {
        $query = GiftDesignation::query()
            ->join('gifts', 'gifts.id', '=', 'gift_designations.gift_id')
            ->where('gifts.status', GiftStatus::Posted)
            ->whereIn('gift_designations.campaign_id', $this->campaignTree($campaign));

        return ($period ?? Period::allTime())->constrain($query, 'gifts.gift_date')
            ->toBase()
            ->selectRaw('gifts.currency, sum(gift_designations.amount_cents) as cents')
            ->groupBy('gifts.currency')
            ->orderBy('gifts.currency')
            ->get()
            ->mapWithKeys(fn (stdClass $row): array => [(string) $row->currency => (int) $row->cents]);
    }

    /**
     * What every campaign raised in the period, each including its appeals at
     * every level, keyed by campaign id and then by currency. A campaign with
     * no posted designation in its tree is left out. The totals match
     * `forCampaign()` for each campaign, read in one query.
     *
     * @return Collection<int, Collection<string, int>>
     */
    public function byCampaign(Period $period): Collection
    {
        $query = GiftDesignation::query()
            ->join('gifts', 'gifts.id', '=', 'gift_designations.gift_id')
            ->where('gifts.status', GiftStatus::Posted)
            ->whereNotNull('gift_designations.campaign_id');

        $own = $period->constrain($query, 'gifts.gift_date')
            ->toBase()
            ->selectRaw('gift_designations.campaign_id, gifts.currency, sum(gift_designations.amount_cents) as cents')
            ->groupBy('gift_designations.campaign_id', 'gifts.currency')
            ->get();

        if ($own->isEmpty()) {
            return new Collection;
        }

        $parents = Campaign::query()->toBase()->pluck('parent_id', 'id');

        /** @var array<int, array<string, int>> $raised */
        $raised = [];

        foreach ($own as $row) {
            $currency = (string) $row->currency;
            $campaignId = (int) $row->campaign_id;
            $seen = [];

            while ($campaignId !== null && ! isset($seen[$campaignId])) {
                $seen[$campaignId] = true;
                $raised[$campaignId][$currency] = ($raised[$campaignId][$currency] ?? 0) + (int) $row->cents;
                $parentId = $parents->get($campaignId);
                $campaignId = $parentId === null ? null : (int) $parentId;
            }
        }

        return (new Collection($raised))->map(fn (array $byCurrency): Collection => (new Collection($byCurrency))->sortKeys());
    }

    /**
     * The number of gifts in the period. A gift counts when it and its
     * reversals net to more than zero, so a voided entry is not counted and
     * its corrected re-entry is.
     */
    public function giftCount(Period $period): int
    {
        $query = Gift::query()->posted();

        $netPerGift = $period->constrain($query, 'gift_date')
            ->toBase()
            ->selectRaw('coalesce(reverses_gift_id, id) as original_id')
            ->groupByRaw('coalesce(reverses_gift_id, id)')
            ->havingRaw('sum(amount_cents) > 0');

        return DB::query()->fromSub($netPerGift, 'net')->count();
    }

    /**
     * The campaign's own id and those of its descendants. `UNION` rather than
     * `UNION ALL` so the walk ends even if the tree were ever to hold a cycle.
     *
     * @return list<int>
     */
    private function campaignTree(Campaign $campaign): array
    {
        $rows = DB::select(<<<'SQL'
            WITH RECURSIVE tree AS (
                SELECT id FROM campaigns WHERE id = ?
                UNION
                SELECT c.id FROM campaigns c JOIN tree t ON c.parent_id = t.id
            )
            SELECT id FROM tree
            SQL, [$campaign->id]);

        return array_values(array_map(fn (stdClass $row): int => (int) $row->id, $rows));
    }
}
