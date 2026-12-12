<?php

declare(strict_types=1);

namespace App\Services\Receipts\Data;

/**
 * One receipt a bulk run would issue: a gift's receipt, or the statement of
 * a constituent or a household, and how it can be sent.
 */
final readonly class ReceiptRecipient
{
    public function __construct(
        public string $name,
        public DeliveryPlan $plan,
        public ?int $giftId = null,
        public ?int $constituentId = null,
        public ?int $householdId = null,
    ) {}
}
