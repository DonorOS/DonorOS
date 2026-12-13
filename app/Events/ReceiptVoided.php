<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\Receipt;

/**
 * A receipt has been voided. The gifts it listed are no longer acknowledged
 * by it.
 */
final readonly class ReceiptVoided implements DomainEvent
{
    public function __construct(
        public int $receiptId,
        public int $receiptNumber,
        public string $receiptType,
        public ?int $constituentId,
        public ?int $householdId,
    ) {}

    public static function from(Receipt $receipt): self
    {
        return new self(
            receiptId: $receipt->id,
            receiptNumber: $receipt->receipt_number,
            receiptType: $receipt->type->value,
            constituentId: $receipt->constituent_id,
            householdId: $receipt->household_id,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::ReceiptVoided;
    }

    public function payload(): array
    {
        return [
            'receipt_id' => $this->receiptId,
            'receipt_number' => $this->receiptNumber,
            'receipt_type' => $this->receiptType,
            'constituent_id' => $this->constituentId,
            'household_id' => $this->householdId,
        ];
    }
}
