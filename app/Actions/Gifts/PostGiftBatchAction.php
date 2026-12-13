<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Enums\GiftBatchStatus;
use App\Events\BatchPosted;
use App\Exceptions\InvariantViolationException;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Events\DomainEventDispatcher;
use App\Services\Gifts\GiftBatchBalanceService;
use Illuminate\Support\Facades\DB;

/**
 * Posts every gift in a batch, or none of them.
 *
 * The batch is checked against its tally sheet again, then each gift is
 * posted through `PostGiftAction` inside one transaction. A gift whose
 * designations do not total its amount stops the whole batch.
 *
 * A batch that differs from its control totals is posted only when the
 * person posting has accepted the difference. The expected values stay on
 * the batch, so the variance remains on record.
 */
final class PostGiftBatchAction
{
    public function __construct(
        private readonly GiftBatchBalanceService $balance,
        private readonly PostGiftAction $postGift,
        private readonly DomainEventDispatcher $events,
    ) {}

    /**
     * @param  bool  $acceptVariance  Post even though the count or total differs from the control totals.
     *
     * @throws InvariantViolationException
     */
    public function handle(GiftBatch $batch, ?User $postedBy = null, bool $acceptVariance = false): GiftBatch
    {
        return DB::transaction(function () use ($batch, $postedBy, $acceptVariance): GiftBatch {
            $batch = GiftBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();

            if ($batch->status === GiftBatchStatus::Posted) {
                throw new InvariantViolationException("Batch {$batch->id} is already posted.");
            }

            $this->balance->assertBalanced($batch, $acceptVariance);

            $batch->forceFill([
                'status' => GiftBatchStatus::Posted,
                'posted_at' => now(),
                'posted_by' => $postedBy?->id,
            ])->save();

            $gifts = $batch->gifts()->orderBy('id')->get();

            foreach ($gifts as $gift) {
                $this->postGift->handle($gift, $postedBy);
            }

            $this->events->raise(BatchPosted::from($batch, $gifts->count(), (int) $gifts->sum('amount_cents')));

            return $batch;
        });
    }
}
