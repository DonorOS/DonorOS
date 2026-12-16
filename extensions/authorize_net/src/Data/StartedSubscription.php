<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Data;

use Carbon\CarbonImmutable;

/**
 * The subscription behind a recurring gift, to be kept with its checkout.
 *
 * One that DonorOS started comes with the customer profile it charges and
 * the day of its first charge. One that is only known from a charge comes
 * with its identifier alone.
 */
final readonly class StartedSubscription
{
    public function __construct(
        public string $subscriptionId,
        public ?string $customerProfileId = null,
        public ?string $paymentProfileId = null,
        public ?CarbonImmutable $startsOn = null,
    ) {}
}
