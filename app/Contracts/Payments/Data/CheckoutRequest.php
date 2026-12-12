<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use App\Enums\RecurringFrequency;
use App\Models\Campaign;
use App\Models\Fund;

/**
 * A gift a donor chose on a giving page, to be paid on a page the gateway
 * hosts. The donor's card or bank details are entered there and never
 * reach DonorOS.
 */
final readonly class CheckoutRequest
{
    /**
     * @param  int  $amountCents  The whole charge, with any fee the donor chose to cover.
     * @param  string  $description  What the donor is paying for, as the gateway's page shows it.
     * @param  RecurringFrequency|null  $frequency  Null for a one-time gift.
     * @param  string  $successUrl  Where the gateway sends the donor after paying.
     * @param  string  $cancelUrl  Where the gateway sends a donor who turns back.
     */
    public function __construct(
        public int $amountCents,
        public string $currency,
        public string $description,
        public string $donorEmail,
        public string $successUrl,
        public string $cancelUrl,
        public Fund $fund,
        public ?Campaign $campaign = null,
        public ?RecurringFrequency $frequency = null,
        public GivingDetails $details = new GivingDetails,
    ) {}
}
