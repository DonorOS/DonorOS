<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Enums\GiftBatchStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Gifts\GiftBatchBalanceService;
use Illuminate\Support\Facades\DB;

/**
 * Posts every gift in a batch, or none of them.
 *
 * The batch is checked against its tally sheet again, then each gift is
 * posted through `PostGiftAction` inside one transaction. A gift whose
 * designations do not total its amount stops the whole batch.
 */
final class PostGiftBatchAction
{
    public function __construct(
        private readonly GiftBatchBalanceService $balance,
        private readonly PostGiftAction $postGift,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(GiftBatch $batch, ?User $postedBy = null): GiftBatch
    {
        return DB::transaction(function () use ($batch, $postedBy): GiftBatch {
            $batch = GiftBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();

            if ($batch->status === GiftBatchStatus::Posted) {
                throw new InvariantViolationException("Batch {$batch->id} is already posted.");
            }

            $this->balance->assertBalanced($batch);

            $batch->forceFill([
                'status' => GiftBatchStatus::Posted,
                'posted_at' => now(),
                'posted_by' => $postedBy?->id,
            ])->save();

            foreach ($batch->gifts()->orderBy('id')->get() as $gift) {
                $this->postGift->handle($gift, $postedBy);
            }

            return $batch;
        });
    }
}
