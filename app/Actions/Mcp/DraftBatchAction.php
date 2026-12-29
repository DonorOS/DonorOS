<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftBatchData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\ManageGiftBatchAction;
use App\Actions\Gifts\RecordGiftAction;
use App\Actions\Mcp\Data\DraftGiftData;
use App\Exceptions\InvariantViolationException;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftBatch;
use App\Models\User;
use App\Services\Organization\OrganizationSettingsService;
use Illuminate\Support\Facades\DB;

/**
 * Opens a batch, and keys draft gifts into an open one, for an AI
 * connection (RFC 003, section 2). Nothing here posts: a batch's gifts stay
 * drafts until a person closes and posts it in DonorOS.
 *
 * It writes through the actions the workspace uses. Its own rules keep a
 * connection to new, positive gifts for records still in use.
 */
final class DraftBatchAction
{
    public function __construct(
        private readonly ManageGiftBatchAction $batches,
        private readonly RecordGiftAction $gifts,
        private readonly OrganizationSettingsService $organization,
    ) {}

    /**
     * @param  string  $createdVia  The connection that opened it, shown beside the batch.
     *
     * @throws InvariantViolationException
     */
    public function stage(GiftBatchData $data, User $openedBy, string $createdVia): GiftBatch
    {
        $this->refuseArchived($data->defaultFund, $data->defaultCampaign);

        return $this->batches->open($data, $openedBy, $createdVia);
    }

    /**
     * @throws InvariantViolationException
     */
    public function addGift(DraftGiftData $data, User $recordedBy): Gift
    {
        if ($data->amountCents <= 0) {
            throw new InvariantViolationException('A draft gift is more than zero. A refund or a correction is made by a person in DonorOS.');
        }

        $this->refuseArchived($data->donor, $data->fund, $data->campaign);

        return DB::transaction(function () use ($data, $recordedBy): Gift {
            $batch = $data->batch;
            $fund = $this->fundFor($data);

            if ($fund === null) {
                throw new InvariantViolationException("Name a fund: batch {$batch->id} has no default fund.");
            }

            $this->refuseArchived($fund);

            return $this->gifts->handle(new GiftData(
                donor: $data->donor,
                giftDate: $data->giftDate ?? $batch->deposit_date ?? now()->toDateString(),
                amountCents: $data->amountCents,
                paymentMethod: $data->paymentMethod ?? $batch->default_payment_method,
                designations: [new DesignationData($fund, campaign: $this->campaignFor($data))],
                currency: $batch->currency,
                checkNumber: filled($data->checkNumber) ? trim((string) $data->checkNumber) : null,
                memo: filled($data->memo) ? trim((string) $data->memo) : null,
                batch: $batch,
                recordedBy: $recordedBy,
            ));
        });
    }

    /**
     * The fund a draft gift goes to: its own, the batch's, or the
     * organization's.
     */
    public function fundFor(DraftGiftData $data): ?Fund
    {
        return $data->fund ?? $data->batch->defaultFund ?? $this->organization->current()->defaultFund;
    }

    public function campaignFor(DraftGiftData $data): ?Campaign
    {
        return $data->campaign ?? $data->batch->defaultCampaign;
    }

    /**
     * @throws InvariantViolationException
     */
    private function refuseArchived(Constituent|Fund|Campaign|null ...$records): void
    {
        foreach ($records as $record) {
            if ($record?->archived_at === null) {
                continue;
            }

            $kind = match (true) {
                $record instanceof Constituent => 'Constituent',
                $record instanceof Fund => 'Fund',
                default => 'Campaign',
            };

            throw new InvariantViolationException("{$kind} {$record->id} is archived, so it is not used for new gifts.");
        }
    }
}
