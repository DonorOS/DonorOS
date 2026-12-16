<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use Carbon\CarbonImmutable;

/**
 * One charge of a subscription that the gateway collected.
 */
final readonly class InstallmentPaid implements GatewayNotification
{
    /**
     * @param  string  $paymentId  The gateway's identifier for this charge, such as its invoice. One gift is recorded for it.
     * @param  string  $subscriptionId  The gateway's identifier for the subscription the charge belongs to.
     * @param  PaymentMethod|null  $paymentMethod  Null when the gateway does not say. The plan's own is then used.
     * @param  list<string>  $references  The gateway's other identifiers for the same charge.
     * @param  GivingDetails|null  $details  What the donor said on a giving page, when the subscription came from one.
     * @param  CarbonImmutable|null  $paymentMethodExpiresOn  Any day of the month the card on file expires in, when the gateway says. Null leaves what the plan has. Never a card number, or any other detail of a card.
     */
    public function __construct(
        public string $paymentId,
        public string $subscriptionId,
        public int $amountCents,
        public string $currency,
        public CarbonImmutable $paidAt,
        public GatewayDonor $donor,
        public RecurringFrequency $frequency,
        public ?PaymentMethod $paymentMethod = null,
        public ?CarbonImmutable $nextChargeOn = null,
        public ?int $fundId = null,
        public ?int $campaignId = null,
        public array $references = [],
        public ?GivingDetails $details = null,
        public ?CarbonImmutable $paymentMethodExpiresOn = null,
    ) {}
}
