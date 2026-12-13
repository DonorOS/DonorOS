<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Enums\GiftBatchStatus;
use App\Events\BatchClosed;
use App\Exceptions\InvariantViolationException;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Events\DomainEventDispatcher;
use App\Services\Gifts\GiftBatchBalanceService;
use Illuminate\Support\Facades\DB;

/**
 * Closes an open batch once its gifts match the tally sheet.
 *
 * Closing and posting are separate steps so that one person can key a batch
 * and another can post it. No gift can be added to a closed batch.
 */
final class CloseGiftBatchAction
{
    public function __construct(
        private readonly GiftBatchBalanceService $balance,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(GiftBatch $batch, ?User $closedBy = null): GiftBatch
    {
        return DB::transaction(function () use ($batch, $closedBy): GiftBatch {
            $batch = GiftBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();

            if ($batch->status !== GiftBatchStatus::Open) {
                throw new InvariantViolationException("Batch {$batch->id} is not open.");
            }

            $this->balance->assertBalanced($batch);

            $batch->forceFill([
                'status' => GiftBatchStatus::Closed,
                'closed_at' => now(),
                'closed_by' => $closedBy?->id,
            ])->save();

            $this->events->raise(BatchClosed::from(
                $batch,
                $batch->gifts()->count(),
                (int) $batch->gifts()->sum('amount_cents'),
            ));

            return $batch;
        });
    }
}
