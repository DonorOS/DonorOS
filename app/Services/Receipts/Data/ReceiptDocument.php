<?php

declare(strict_types=1);

namespace App\Services\Receipts\Data;

use App\Enums\ReceiptType;

/**
 * The content of a receipt or annual statement before it is issued: who it
 * is for, which gifts it covers, and the totals it states.
 *
 * It is built from hard credit only. A soft credit never appears on it.
 */
final class ReceiptDocument
{
    /**
     * The total of the cash gifts, as stated on the receipt.
     */
    public int $totalAmountCents {
        get => array_sum(array_map(
            fn (ReceiptLine $line): int => $line->isNonCash ? 0 : $line->amountCents,
            $this->lines,
        ));
    }

    /**
     * The tax-deductible total of the cash gifts, as stated on the receipt.
     */
    public int $totalTaxDeductibleCents {
        get => array_sum(array_map(
            fn (ReceiptLine $line): int => $line->isNonCash ? 0 : $line->taxDeductibleCents,
            $this->lines,
        ));
    }

    /**
     * The value of the goods and services received for the cash gifts.
     */
    public int $totalFairMarketValueCents {
        get => array_sum(array_map(
            fn (ReceiptLine $line): int => $line->isNonCash ? 0 : $line->fairMarketValueCents,
            $this->lines,
        ));
    }

    /**
     * Whether any gift was made in exchange for goods or services, or is
     * deductible only in part.
     */
    public bool $hasBenefits {
        get => array_any($this->lines, fn (ReceiptLine $line): bool => $line->hasBenefits());
    }

    public bool $hasNonCash {
        get => array_any($this->lines, fn (ReceiptLine $line): bool => $line->isNonCash);
    }

    /**
     * The gifts the receipt acknowledges. A line that only carries a refund
     * of an earlier gift is stated on the document but acknowledges nothing.
     *
     * @var list<int>
     */
    public array $giftIds {
        get => array_values(array_unique(array_map(
            fn (ReceiptLine $line): int => $line->giftId,
            array_filter($this->lines, fn (ReceiptLine $line): bool => $line->amountCents > 0),
        )));
    }

    /**
     * @param  list<string>|null  $recipientAddress  The address lines it is sent to.
     * @param  list<ReceiptLine>  $lines
     */
    public function __construct(
        public readonly ReceiptType $type,
        public readonly ?int $constituentId,
        public readonly ?int $householdId,
        public readonly string $recipientName,
        public readonly ?array $recipientAddress,
        public readonly ?string $recipientEmail,
        public readonly ?string $periodStart,
        public readonly ?string $periodEnd,
        public readonly string $currency,
        public readonly array $lines,
    ) {}

    /**
     * The values stored with the issued receipt.
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'type' => $this->type->value,
            'recipient' => [
                'constituent_id' => $this->constituentId,
                'household_id' => $this->householdId,
                'name' => $this->recipientName,
                'address' => $this->recipientAddress,
                'email' => $this->recipientEmail,
            ],
            'period' => [
                'start' => $this->periodStart,
                'end' => $this->periodEnd,
            ],
            'currency' => $this->currency,
            'lines' => array_map(fn (ReceiptLine $line): array => $line->toArray(), $this->lines),
            'total_amount_cents' => $this->totalAmountCents,
            'total_fair_market_value_cents' => $this->totalFairMarketValueCents,
            'total_tax_deductible_cents' => $this->totalTaxDeductibleCents,
        ];
    }
}
