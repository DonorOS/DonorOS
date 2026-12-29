<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Actions\Data;

use App\Enums\PaymentMethod;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\User;
use DateTimeInterface;

/**
 * What arrived from an employer: enough to record its gift in the ledger.
 */
final readonly class MatchReceipt
{
    /**
     * @param  int  $amountCents  What the employer gave, which may differ from what was expected.
     * @param  Fund  $fund  The fund the employer's gift goes to.
     */
    public function __construct(
        public int $amountCents,
        public DateTimeInterface|string $receivedOn,
        public PaymentMethod $paymentMethod,
        public Fund $fund,
        public ?Campaign $campaign = null,
        public ?string $checkNumber = null,
        public ?User $recordedBy = null,
    ) {}
}
