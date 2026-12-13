<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\Receipt;

/**
 * A receipt for one gift, or a statement for a year, has been issued.
 */
final readonly class ReceiptIssued implements DomainEvent
{
    /**
     * @param  int|null  $constituentId  The recipient, unless the receipt is a household's.
     * @param  int|null  $householdId  The household, for a joint statement.
     * @param  list<int>  $giftIds  The gifts it acknowledges.
     * @param  int|null  $replacesReceiptId  The voided receipt it replaces.
     * @param  int|null  $receiptRunId  The bulk run that issued it.
     */
    public function __construct(
        public int $receiptId,
        public int $receiptNumber,
        public string $receiptType,
        public ?int $constituentId,
        public ?int $householdId,
        public int $totalAmountCents,
        public int $totalTaxDeductibleCents,
        public string $currency,
        public array $giftIds,
        public ?int $replacesReceiptId,
        public ?int $receiptRunId,
    ) {}

    /**
     * @param  list<int>  $giftIds
     */
    public static function from(Receipt $receipt, array $giftIds): self
    {
        return new self(
            receiptId: $receipt->id,
            receiptNumber: $receipt->receipt_number,
            receiptType: $receipt->type->value,
            constituentId: $receipt->constituent_id,
            householdId: $receipt->household_id,
            totalAmountCents: $receipt->total_amount_cents,
            totalTaxDeductibleCents: $receipt->total_tax_deductible_cents,
            currency: $receipt->currency,
            giftIds: $giftIds,
            replacesReceiptId: $receipt->replaces_receipt_id,
            receiptRunId: $receipt->receipt_run_id,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::ReceiptIssued;
    }

    public function payload(): array
    {
        return [
            'receipt_id' => $this->receiptId,
            'receipt_number' => $this->receiptNumber,
            'receipt_type' => $this->receiptType,
            'constituent_id' => $this->constituentId,
            'household_id' => $this->householdId,
            'total_amount_cents' => $this->totalAmountCents,
            'total_tax_deductible_cents' => $this->totalTaxDeductibleCents,
            'currency' => $this->currency,
            'gift_ids' => $this->giftIds,
            'replaces_receipt_id' => $this->replacesReceiptId,
            'receipt_run_id' => $this->receiptRunId,
        ];
    }
}
