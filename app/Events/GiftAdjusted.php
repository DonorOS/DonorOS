<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;

/**
 * A posted gift has been corrected. The original stays in the ledger, a
 * reversal takes it out, and a replacement records what should have been
 * entered. `GiftReversed` and `GiftPosted` are raised for those two entries
 * first.
 */
final readonly class GiftAdjusted implements DomainEvent
{
    /**
     * @param  int  $constituentId  The legal donor of the replacement.
     */
    public function __construct(
        public int $originalGiftId,
        public int $reversalGiftId,
        public int $replacementGiftId,
        public int $constituentId,
    ) {}

    public function type(): DomainEventType
    {
        return DomainEventType::GiftAdjusted;
    }

    public function payload(): array
    {
        return [
            'original_gift_id' => $this->originalGiftId,
            'reversal_gift_id' => $this->reversalGiftId,
            'replacement_gift_id' => $this->replacementGiftId,
            'constituent_id' => $this->constituentId,
        ];
    }
}
