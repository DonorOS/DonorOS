<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

/**
 * What a gateway keeps of a payment: a share of it and a fixed amount.
 */
final readonly class FeeSchedule
{
    /**
     * @param  int  $basisPoints  The share, in hundredths of a percent: 290 is 2.9%.
     * @param  int  $fixedCents  The fixed amount, in the currency's smallest unit.
     */
    public function __construct(
        public int $basisPoints,
        public int $fixedCents,
    ) {}

    /**
     * What to add to a gift so that the organization receives the gift in
     * full after the fee, which is charged on the larger amount. Rounded
     * up to the cent, in whole numbers throughout.
     */
    public function toCover(int $amountCents): int
    {
        if ($amountCents <= 0 || $this->basisPoints >= 10_000) {
            return 0;
        }

        $kept = 10_000 - $this->basisPoints;
        $total = intdiv(($amountCents + $this->fixedCents) * 10_000 + $kept - 1, $kept);

        return max(0, $total - $amountCents);
    }

    /**
     * The share as a percentage, such as "2.9%".
     */
    public function percentLabel(): string
    {
        $whole = intdiv($this->basisPoints, 100);
        $hundredths = $this->basisPoints % 100;

        return $hundredths === 0
            ? "{$whole}%"
            : $whole.'.'.rtrim(sprintf('%02d', $hundredths), '0').'%';
    }
}
