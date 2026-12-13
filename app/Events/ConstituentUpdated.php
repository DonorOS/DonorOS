<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\Constituent;

/**
 * A constituent's own details have been saved: names, contact details, and
 * preferences.
 */
final readonly class ConstituentUpdated implements DomainEvent
{
    public function __construct(
        public int $constituentId,
        public string $constituentType,
        public ?int $householdId,
    ) {}

    public static function from(Constituent $constituent): self
    {
        return new self(
            constituentId: $constituent->id,
            constituentType: $constituent->type->value,
            householdId: $constituent->household_id,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::ConstituentUpdated;
    }

    public function payload(): array
    {
        return [
            'constituent_id' => $this->constituentId,
            'constituent_type' => $this->constituentType,
            'household_id' => $this->householdId,
        ];
    }
}
