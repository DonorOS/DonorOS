<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\Gift;

/**
 * A gift has entered the ledger: recorded on its own, posted with its batch,
 * reported by a gateway, or imported. Every entry that is not a reversal
 * raises this once.
 */
final readonly class GiftPosted implements DomainEvent
{
    /**
     * @param  int  $constituentId  The legal donor.
     * @param  string  $giftDate  As `Y-m-d`.
     * @param  int|null  $replacesGiftId  The gift this entry corrects, when it is the replacement in an adjustment.
     * @param  string|null  $processor  The gateway that reported the payment, by its name.
     */
    public function __construct(
        public int $giftId,
        public int $constituentId,
        public int $amountCents,
        public string $currency,
        public string $giftDate,
        public string $paymentMethod,
        public bool $isAnonymous,
        public ?int $batchId,
        public ?int $pledgeId,
        public ?int $recurringPlanId,
        public ?int $givingPageId,
        public ?int $replacesGiftId,
        public ?string $processor,
    ) {}

    public static function from(Gift $gift): self
    {
        return new self(
            giftId: $gift->id,
            constituentId: $gift->donor_id,
            amountCents: $gift->amount_cents,
            currency: $gift->currency,
            giftDate: $gift->gift_date->toDateString(),
            paymentMethod: $gift->payment_method->value,
            isAnonymous: $gift->is_anonymous,
            batchId: $gift->batch_id,
            pledgeId: $gift->pledge_id,
            recurringPlanId: $gift->recurring_plan_id,
            givingPageId: $gift->giving_page_id,
            replacesGiftId: $gift->replaces_gift_id,
            processor: $gift->processor,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::GiftPosted;
    }

    public function payload(): array
    {
        return [
            'gift_id' => $this->giftId,
            'constituent_id' => $this->constituentId,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'gift_date' => $this->giftDate,
            'payment_method' => $this->paymentMethod,
            'is_anonymous' => $this->isAnonymous,
            'batch_id' => $this->batchId,
            'pledge_id' => $this->pledgeId,
            'recurring_plan_id' => $this->recurringPlanId,
            'giving_page_id' => $this->givingPageId,
            'replaces_gift_id' => $this->replacesGiftId,
            'processor' => $this->processor,
        ];
    }
}
