<?php

declare(strict_types=1);

namespace DonorOS\NeonCrm\Mapping;

/**
 * One payment of a donation, or one toward a pledge, on its way to be a gift.
 */
final readonly class PaymentPart
{
    /**
     * @param  string  $id  The legacy ID its gift takes.
     * @param  string  $outcome  Whether it was received, what it is left out as, or why it cannot be told.
     * @param  string  $amount  As Neon CRM gave it.
     */
    public function __construct(
        public string $id,
        public Record $payment,
        public string $outcome,
        public string $amount,
        public string $date,
        public string $method,
    ) {}
}
