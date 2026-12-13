<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\GiftBatch;

/**
 * A batch has been posted, and every gift in it with it. `GiftPosted` is
 * raised for each gift first.
 */
final readonly class BatchPosted implements DomainEvent
{
    /**
     * @param  string|null  $depositDate  As `Y-m-d`.
     */
    public function __construct(
        public int $batchId,
        public int $giftCount,
        public int $totalCents,
        public string $currency,
        public ?string $depositDate,
    ) {}

    public static function from(GiftBatch $batch, int $giftCount, int $totalCents): self
    {
        return new self(
            batchId: $batch->id,
            giftCount: $giftCount,
            totalCents: $totalCents,
            currency: $batch->currency,
            depositDate: $batch->deposit_date?->toDateString(),
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::BatchPosted;
    }

    public function payload(): array
    {
        return [
            'batch_id' => $this->batchId,
            'gift_count' => $this->giftCount,
            'total_cents' => $this->totalCents,
            'currency' => $this->currency,
            'deposit_date' => $this->depositDate,
        ];
    }
}
