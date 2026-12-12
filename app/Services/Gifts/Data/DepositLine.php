<?php

declare(strict_types=1);

namespace App\Services\Gifts\Data;

/**
 * One item of a deposit: a check or other payment, who it is from, and
 * where it goes.
 */
final readonly class DepositLine
{
    public function __construct(
        public ?string $checkNumber,
        public string $donorName,
        public string $paymentMethod,
        public string $giftDate,
        public string $funds,
        public int $amountCents,
    ) {}
}
