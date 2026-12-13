<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;

/**
 * A duplicate has been merged into the record that is kept. The duplicate
 * is archived, and what it held now belongs to the other.
 */
final readonly class ConstituentMerged implements DomainEvent
{
    /**
     * @param  int  $constituentId  The record that was kept.
     * @param  int  $mergedConstituentId  The duplicate.
     */
    public function __construct(
        public int $constituentId,
        public int $mergedConstituentId,
    ) {}

    public function type(): DomainEventType
    {
        return DomainEventType::ConstituentMerged;
    }

    public function payload(): array
    {
        return [
            'constituent_id' => $this->constituentId,
            'merged_constituent_id' => $this->mergedConstituentId,
        ];
    }
}
