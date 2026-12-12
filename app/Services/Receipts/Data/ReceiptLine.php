<?php

declare(strict_types=1);

namespace App\Services\Receipts\Data;

/**
 * One gift as it is stated on a receipt, net of any refund.
 *
 * A non-cash gift is described and its value is not stated, so its amounts
 * are left out of the receipt totals.
 */
final readonly class ReceiptLine
{
    public function __construct(
        public int $giftId,
        public string $giftDate,
        public int $donorId,
        public string $donorName,
        public string $paymentMethod,
        public bool $isNonCash,
        public int $amountCents,
        public int $fairMarketValueCents,
        public int $taxDeductibleCents,
        public ?string $assetDescription,
        public ?string $designation = null,
    ) {}

    /**
     * Whether the donor received something in return, or only part of the
     * gift is deductible. The value of a non-cash gift is never stated.
     */
    public function hasBenefits(): bool
    {
        return ! $this->isNonCash
            && ($this->fairMarketValueCents > 0 || $this->taxDeductibleCents < $this->amountCents);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'gift_id' => $this->giftId,
            'gift_date' => $this->giftDate,
            'donor_id' => $this->donorId,
            'donor_name' => $this->donorName,
            'payment_method' => $this->paymentMethod,
            'is_non_cash' => $this->isNonCash,
            'amount_cents' => $this->isNonCash ? null : $this->amountCents,
            'fair_market_value_cents' => $this->isNonCash ? null : $this->fairMarketValueCents,
            'tax_deductible_cents' => $this->isNonCash ? null : $this->taxDeductibleCents,
            'asset_description' => $this->assetDescription,
            'designation' => $this->designation,
        ];
    }
}
