<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\Gift;

/**
 * A reversal has entered the ledger: a refund, a returned payment, a lost
 * dispute, or the first half of a correction. Its amount is negative.
 */
final readonly class GiftReversed implements DomainEvent
{
    /**
     * @param  int  $giftId  The reversal entry.
     * @param  int  $reversesGiftId  The gift it reverses.
     * @param  int  $constituentId  The legal donor.
     * @param  int  $amountCents  Negative.
     * @param  string  $giftDate  As `Y-m-d`.
     * @param  string|null  $processor  The gateway that reported the refund or dispute, by its name.
     */
    public function __construct(
        public int $giftId,
        public int $reversesGiftId,
        public int $constituentId,
        public int $amountCents,
        public string $currency,
        public string $giftDate,
        public ?string $reason,
        public ?string $processor,
    ) {}

    public static function from(Gift $reversal): self
    {
        return new self(
            giftId: $reversal->id,
            reversesGiftId: (int) $reversal->reverses_gift_id,
            constituentId: $reversal->donor_id,
            amountCents: $reversal->amount_cents,
            currency: $reversal->currency,
            giftDate: $reversal->gift_date->toDateString(),
            reason: $reversal->reversal_reason?->value,
            processor: $reversal->processor,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::GiftReversed;
    }

    public function payload(): array
    {
        return [
            'gift_id' => $this->giftId,
            'reverses_gift_id' => $this->reversesGiftId,
            'constituent_id' => $this->constituentId,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'gift_date' => $this->giftDate,
            'reason' => $this->reason,
            'processor' => $this->processor,
        ];
    }
}
