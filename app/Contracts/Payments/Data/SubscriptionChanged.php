<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use Carbon\CarbonImmutable;

/**
 * A subscription as the gateway now has it. A null leaves that part of the
 * plan as it is.
 */
final readonly class SubscriptionChanged implements GatewayNotification
{
    /**
     * @param  CarbonImmutable|null  $paymentMethodExpiresOn  Any day of the month the card on file expires in, when the gateway says. Never a card number, or any other detail of a card.
     */
    public function __construct(
        public string $subscriptionId,
        public ?RecurringPlanStatus $status = null,
        public ?int $amountCents = null,
        public ?RecurringFrequency $frequency = null,
        public ?CarbonImmutable $nextChargeOn = null,
        public ?CarbonImmutable $canceledAt = null,
        public ?CarbonImmutable $paymentMethodExpiresOn = null,
    ) {}
}
