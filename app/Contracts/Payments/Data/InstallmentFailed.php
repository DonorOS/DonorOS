<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use Carbon\CarbonImmutable;

/**
 * A charge of a subscription that the gateway could not collect.
 */
final readonly class InstallmentFailed implements GatewayNotification
{
    /**
     * @param  string  $paymentId  The identifier the charge's gift is recorded under once it is paid.
     * @param  int  $attemptCount  How many times the gateway has tried this charge.
     * @param  CarbonImmutable|null  $nextAttemptAt  When it will try again. Null when it has given up.
     * @param  string|null  $reason  Why the charge failed, in the driver's own few words for the gateway's code, such as "Insufficient funds". Never the gateway's message or any part of its payload, which can hold a donor's details. Staff read it, and it is kept to one short line.
     */
    public function __construct(
        public string $paymentId,
        public string $subscriptionId,
        public int $attemptCount,
        public CarbonImmutable $failedAt,
        public ?CarbonImmutable $nextAttemptAt = null,
        public ?string $reason = null,
    ) {}
}
