<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use App\Enums\ReversalReason;
use Carbon\CarbonImmutable;

/**
 * Money that went back to the donor: a refund, or a dispute the gateway
 * settled against the organization.
 */
final readonly class PaymentReturned implements GatewayNotification
{
    /**
     * @param  list<string>  $paymentIds  Every identifier the gift for this payment may have been recorded under.
     * @param  int  $amountCents  The amount returned. For a refund it is the total refunded so far, and for a dispute the amount withdrawn.
     * @param  bool  $isRunningTotal  Whether the amount is a total so far, of which only the part not yet reversed is new.
     * @param  string  $reference  An identifier for this return that is the same however often it is reported.
     */
    public function __construct(
        public array $paymentIds,
        public int $amountCents,
        public bool $isRunningTotal,
        public string $currency,
        public CarbonImmutable $returnedAt,
        public ReversalReason $reason,
        public string $reference,
    ) {}
}
