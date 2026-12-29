<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Actions;

use App\Actions\Gifts\Data\DesignationData;
use App\Actions\Gifts\Data\GiftData;
use App\Actions\Gifts\Data\SoftCreditData;
use App\Actions\Gifts\RecordGiftAction;
use App\Enums\SoftCreditType;
use App\Exceptions\InvariantViolationException;
use DonorOS\MatchingGifts\Actions\Data\MatchReceipt;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Record that an employer's match arrived.
 *
 * The employer's gift is the core's to record: this calls `RecordGiftAction`,
 * as the workspace does, with the employer as the donor and a soft credit
 * to the person whose gift was matched. The match then points to that gift.
 * Both are saved together, or neither is.
 */
final class RecordMatchReceivedAction
{
    public function __construct(private readonly RecordGiftAction $recordGift) {}

    /**
     * @throws InvariantViolationException
     */
    public function handle(GiftMatch $match, MatchReceipt $receipt): GiftMatch
    {
        return DB::transaction(function () use ($match, $receipt): GiftMatch {
            $match = GiftMatch::query()->lockForUpdate()->with(['gift.donor', 'employer'])->findOrFail($match->id);

            if (! $match->status->isOpen()) {
                throw new InvariantViolationException("This match is already marked {$match->status->getLabel()}.");
            }

            if ($match->employer === null) {
                throw new InvariantViolationException('The employer is no longer on file. Mark this match as not coming, and expect one from the employer as it is on file now.');
            }

            $gift = $this->recordGift->handle(new GiftData(
                donor: $match->employer,
                giftDate: $receipt->receivedOn,
                amountCents: $receipt->amountCents,
                paymentMethod: $receipt->paymentMethod,
                designations: [new DesignationData($receipt->fund, campaign: $receipt->campaign)],
                currency: $match->currency,
                checkNumber: $receipt->checkNumber,
                memo: 'Employer match of gift '.$match->gift_id.'.',
                softCredits: [new SoftCreditData($match->gift->donor, SoftCreditType::EmployerMatch)],
                recordedBy: $receipt->recordedBy,
            ));

            $match->update([
                'status' => MatchStatus::Received,
                'received_on' => Carbon::parse($receipt->receivedOn)->startOfDay(),
                'received_gift_id' => $gift->id,
            ]);

            return $match;
        });
    }
}
