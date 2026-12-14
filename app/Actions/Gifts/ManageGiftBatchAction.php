<?php

declare(strict_types=1);

namespace App\Actions\Gifts;

use App\Actions\Gifts\Data\GiftBatchData;
use App\Enums\GiftBatchStatus;
use App\Exceptions\InvariantViolationException;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Mcp\Data\McpConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Opens a batch and keeps its header until it is posted.
 *
 * A batch is a real row from the moment it is opened, and every gift keyed
 * into it is a draft row of its own, so nothing entered is held in a browser
 * waiting to be saved. Closing and posting belong to `CloseGiftBatchAction`
 * and `PostGiftBatchAction`.
 */
final class ManageGiftBatchAction
{
    /**
     * @param  string|null  $createdVia  The AI connection that opened it, if one did.
     *
     * @throws InvariantViolationException
     */
    public function open(GiftBatchData $data, ?User $openedBy = null, ?string $createdVia = null): GiftBatch
    {
        $attributes = $this->attributes($data);

        return DB::transaction(fn (): GiftBatch => GiftBatch::create([
            ...$attributes,
            'currency' => $data->currency,
            'created_by' => $openedBy?->id,
            'created_via' => $createdVia === null ? null : McpConnection::clean($createdVia),
        ]));
    }

    /**
     * Change the header of an open batch. Its currency is fixed once it is
     * opened, because every gift in it shares it.
     *
     * @throws InvariantViolationException
     */
    public function update(GiftBatch $batch, GiftBatchData $data): GiftBatch
    {
        $attributes = $this->attributes($data);

        return DB::transaction(function () use ($batch, $attributes): GiftBatch {
            $batch = $this->lock($batch);

            if ($batch->status !== GiftBatchStatus::Open) {
                throw new InvariantViolationException("Batch {$batch->id} is not open, so it cannot be changed.");
            }

            $batch->update($attributes);

            return $batch;
        });
    }

    /**
     * Open a closed batch again, so that its gifts can be corrected.
     *
     * @throws InvariantViolationException
     */
    public function reopen(GiftBatch $batch): GiftBatch
    {
        return DB::transaction(function () use ($batch): GiftBatch {
            $batch = $this->lock($batch);

            if ($batch->status !== GiftBatchStatus::Closed) {
                throw new InvariantViolationException("Batch {$batch->id} is not closed.");
            }

            $batch->forceFill(['status' => GiftBatchStatus::Open, 'closed_at' => null, 'closed_by' => null])->save();

            return $batch;
        });
    }

    /**
     * Delete an open batch that holds no gifts.
     *
     * @throws InvariantViolationException
     */
    public function discard(GiftBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $batch = $this->lock($batch);

            if ($batch->status !== GiftBatchStatus::Open) {
                throw new InvariantViolationException("Batch {$batch->id} is not open, so it cannot be discarded.");
            }

            if ($batch->gifts()->exists()) {
                throw new InvariantViolationException('Remove the gifts in the batch before discarding it.');
            }

            $batch->delete();
        });
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvariantViolationException
     */
    private function attributes(GiftBatchData $data): array
    {
        $name = filled($data->name) ? trim((string) $data->name) : null;

        if ($name !== null && mb_strlen($name) > 255) {
            throw new InvariantViolationException('The batch name can be at most 255 characters.');
        }

        if (preg_match('/^[A-Z]{3}$/', $data->currency) !== 1) {
            throw new InvariantViolationException('The currency must be a three-letter ISO 4217 code in upper case.');
        }

        if ($data->defaultPaymentMethod->isNonCash()) {
            throw new InvariantViolationException(
                'A stock or in-kind gift needs a description, so it cannot be the payment method a batch starts each row with.',
            );
        }

        if ($data->expectedCount !== null && $data->expectedCount < 0) {
            throw new InvariantViolationException('The expected number of gifts cannot be negative.');
        }

        if ($data->expectedTotalCents !== null && $data->expectedTotalCents < 0) {
            throw new InvariantViolationException('The control total cannot be negative.');
        }

        return [
            'name' => $name,
            'deposit_date' => $data->depositDate === null
                ? CarbonImmutable::today()
                : CarbonImmutable::parse($data->depositDate)->startOfDay(),
            'default_payment_method' => $data->defaultPaymentMethod,
            'default_fund_id' => $data->defaultFund?->id,
            'default_campaign_id' => $data->defaultCampaign?->id,
            'expected_count' => $data->expectedCount,
            'expected_total_cents' => $data->expectedTotalCents,
        ];
    }

    private function lock(GiftBatch $batch): GiftBatch
    {
        return GiftBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();
    }
}
