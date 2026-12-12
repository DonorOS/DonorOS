<?php

declare(strict_types=1);

namespace App\Services\Giving\Data;

use Carbon\CarbonImmutable;

/**
 * What a constituent or a household gave in one currency.
 *
 * Hard credit is money the donor legally gave, net of reversals. Soft credit
 * is recognition for gifts someone else made. They are reported separately,
 * and only hard credit is revenue.
 */
final class GivingSummary
{
    /**
     * Hard credit plus soft credit. For recognition lists only: two
     * constituents can be credited for one gift, so recognition totals must
     * never be added together.
     */
    public int $recognitionCents {
        get => $this->hardCreditCents + $this->softCreditCents;
    }

    public function __construct(
        public readonly string $currency,
        public readonly int $hardCreditCents,
        public readonly int $softCreditCents,
        public readonly int $giftCount,
        public readonly ?CarbonImmutable $firstGiftOn,
        public readonly ?CarbonImmutable $lastGiftOn,
        public readonly int $taxDeductibleCents = 0,
    ) {}
}
