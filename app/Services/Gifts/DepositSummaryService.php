<?php

declare(strict_types=1);

namespace App\Services\Gifts;

use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\GiftDesignation;
use App\Services\Gifts\Data\DepositLine;
use App\Services\Gifts\Data\DepositSummary;

/**
 * Lays a batch out as a deposit: each check with its donor and funds, in
 * check-number order, with the count, the total, and the total to each fund.
 */
final class DepositSummaryService
{
    public function __construct(
        private readonly GiftBatchSummaryService $summaries,
    ) {}

    public function for(GiftBatch $batch): DepositSummary
    {
        $summary = $this->summaries->for($batch);

        $lines = array_values($batch->gifts()
            ->with(['donor', 'designations.fund'])
            ->get()
            ->sortBy([
                fn (Gift $a, Gift $b): int => strnatcasecmp((string) $a->check_number, (string) $b->check_number),
                fn (Gift $a, Gift $b): int => strcasecmp($a->donor->sort_name, $b->donor->sort_name),
                fn (Gift $a, Gift $b): int => $a->id <=> $b->id,
            ])
            ->map(fn (Gift $gift): DepositLine => new DepositLine(
                checkNumber: $gift->check_number,
                donorName: $gift->donor->display_name,
                paymentMethod: $gift->payment_method->getLabel(),
                giftDate: $gift->gift_date->toDateString(),
                funds: $gift->designations->map(fn (GiftDesignation $designation): string => $designation->fund->name)->unique()->join(', '),
                amountCents: $gift->amount_cents,
            ))
            ->all());

        return new DepositSummary(
            batchId: $batch->id,
            batchName: $batch->name ?? "Batch {$batch->id}",
            status: $batch->status->getLabel(),
            depositDate: $batch->deposit_date,
            currency: $summary->currency,
            count: $summary->count,
            totalCents: $summary->totalCents,
            lines: $lines,
            funds: $summary->funds,
        );
    }
}
