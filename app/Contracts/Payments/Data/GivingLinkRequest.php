<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use App\Enums\RecurringFrequency;
use App\Models\Campaign;
use App\Models\Fund;

/**
 * A page hosted by the gateway where a donor can give a set amount to a
 * fund, once or on a schedule.
 */
final readonly class GivingLinkRequest
{
    /**
     * @param  RecurringFrequency|null  $frequency  Null for a one-time gift.
     */
    public function __construct(
        public int $amountCents,
        public string $currency,
        public Fund $fund,
        public ?Campaign $campaign = null,
        public ?RecurringFrequency $frequency = null,
    ) {}
}
