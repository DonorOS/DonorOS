<?php

declare(strict_types=1);

namespace App\Services\Gifts;

use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GiftDesignation;
use App\Services\Gifts\Data\FundSubtotal;
use App\Services\Gifts\Data\GiftBatchSummary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Totals a batch for its reconciliation bar and its review before posting.
 *
 * The figures count every gift in the batch, draft or posted. They are the
 * batch's own tally and are never part of revenue: revenue reads posted
 * gifts only.
 */
final class GiftBatchSummaryService
{
    public function for(GiftBatch $batch): GiftBatchSummary
    {
        $totals = Gift::query()
            ->where('batch_id', $batch->id)
            ->toBase()
            ->selectRaw('count(*) as gift_count, coalesce(sum(amount_cents), 0) as total_cents, max(updated_at) as last_saved_at')
            ->first();

        $lastSavedAt = $totals?->last_saved_at;

        return new GiftBatchSummary(
            currency: $batch->currency,
            count: (int) $totals?->gift_count,
            totalCents: (int) $totals?->total_cents,
            expectedCount: $batch->expected_count,
            expectedTotalCents: $batch->expected_total_cents,
            funds: $this->funds($batch),
            duplicateGiftIds: $this->duplicateGiftIds($batch),
            lastSavedAt: $lastSavedAt === null ? null : CarbonImmutable::parse((string) $lastSavedAt),
        );
    }

    /**
     * @return list<FundSubtotal>
     */
    private function funds(GiftBatch $batch): array
    {
        return array_values(GiftDesignation::query()
            ->join('gifts', 'gifts.id', '=', 'gift_designations.gift_id')
            ->join('funds', 'funds.id', '=', 'gift_designations.fund_id')
            ->where('gifts.batch_id', $batch->id)
            ->toBase()
            ->selectRaw('funds.name as fund_name, count(distinct gifts.id) as gift_count, sum(gift_designations.amount_cents) as total_cents')
            ->groupBy('funds.id', 'funds.name')
            ->orderByRaw('sum(gift_designations.amount_cents) desc')
            ->orderBy('funds.name')
            ->get()
            ->map(fn (stdClass $row): FundSubtotal => new FundSubtotal(
                fundName: (string) $row->fund_name,
                giftCount: (int) $row->gift_count,
                totalCents: (int) $row->total_cents,
            ))
            ->all());
    }

    /**
     * The gifts whose donor and check number appear more than once in the batch.
     *
     * @return list<int>
     */
    private function duplicateGiftIds(GiftBatch $batch): array
    {
        $repeated = DB::table('gifts')
            ->where('batch_id', $batch->id)
            ->whereNotNull('check_number')
            ->groupBy('donor_id', 'check_number')
            ->havingRaw('count(*) > 1')
            ->select('donor_id', 'check_number');

        return array_values(Gift::query()
            ->where('batch_id', $batch->id)
            ->joinSub($repeated, 'repeated', fn ($join) => $join
                ->on('repeated.donor_id', '=', 'gifts.donor_id')
                ->on('repeated.check_number', '=', 'gifts.check_number'))
            ->orderBy('gifts.id')
            ->pluck('gifts.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }
}
