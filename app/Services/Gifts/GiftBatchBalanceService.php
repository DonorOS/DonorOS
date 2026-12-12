<?php

declare(strict_types=1);

namespace App\Services\Gifts;

use App\Exceptions\InvariantViolationException;
use App\Models\GiftBatch;

/**
 * Checks a batch against its tally sheet before it is closed or posted.
 */
final class GiftBatchBalanceService
{
    /**
     * Confirm that the batch holds gifts and that their count and total equal
     * the expected values. An expected value left empty is not checked.
     *
     * @param  bool  $allowVariance  The person posting has seen the difference from the control totals and accepted it.
     *
     * @throws InvariantViolationException
     */
    public function assertBalanced(GiftBatch $batch, bool $allowVariance = false): void
    {
        $count = $batch->gifts()->count();
        $totalCents = (int) $batch->gifts()->sum('amount_cents');

        if ($count === 0) {
            throw new InvariantViolationException("Batch {$batch->id} has no gifts.");
        }

        if ($allowVariance) {
            return;
        }

        if ($batch->expected_count !== null && $batch->expected_count !== $count) {
            throw InvariantViolationException::batchCountMismatch($batch->id, $batch->expected_count, $count);
        }

        if ($batch->expected_total_cents !== null && $batch->expected_total_cents !== $totalCents) {
            throw InvariantViolationException::batchTotalMismatch(
                $batch->id,
                $batch->expected_total_cents,
                $totalCents,
                $batch->currency,
            );
        }
    }
}
