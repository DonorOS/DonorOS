<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use App\Enums\PaymentMethod;
use Carbon\CarbonImmutable;

/**
 * A one-time payment the gateway collected in full.
 */
final readonly class PaymentSucceeded implements GatewayNotification
{
    /**
     * @param  string  $paymentId  The gateway's identifier for the payment. One gift is recorded for it, however often it is reported.
     * @param  int  $amountCents  In the currency's smallest unit.
     * @param  int|null  $fundId  The fund the payment's metadata names, if any.
     * @param  int|null  $campaignId  The campaign the payment's metadata names, if any.
     * @param  list<string>  $references  The gateway's other identifiers for the same payment, kept with the gift.
     * @param  GivingDetails|null  $details  What the donor said on a giving page, when the payment came from one.
     */
    public function __construct(
        public string $paymentId,
        public int $amountCents,
        public string $currency,
        public CarbonImmutable $paidAt,
        public PaymentMethod $paymentMethod,
        public GatewayDonor $donor,
        public ?int $fundId = null,
        public ?int $campaignId = null,
        public array $references = [],
        public ?GivingDetails $details = null,
    ) {}
}
