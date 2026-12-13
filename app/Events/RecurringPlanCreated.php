<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\RecurringPlan;

/**
 * A recurring plan has begun. A plan is created with its first payment,
 * which raises `GiftPosted` as well.
 */
final readonly class RecurringPlanCreated implements DomainEvent
{
    public function __construct(
        public int $recurringPlanId,
        public int $constituentId,
        public int $amountCents,
        public string $currency,
        public string $frequency,
        public string $status,
    ) {}

    public static function from(RecurringPlan $plan): self
    {
        return new self(
            recurringPlanId: $plan->id,
            constituentId: $plan->constituent_id,
            amountCents: $plan->amount_cents,
            currency: $plan->currency,
            frequency: $plan->frequency->value,
            status: $plan->status->value,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::RecurringPlanCreated;
    }

    public function payload(): array
    {
        return [
            'recurring_plan_id' => $this->recurringPlanId,
            'constituent_id' => $this->constituentId,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'frequency' => $this->frequency,
            'status' => $this->status,
        ];
    }
}
