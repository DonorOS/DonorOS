<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\RecurringPlan;

/**
 * A recurring plan has been canceled. It takes no more payments.
 */
final readonly class RecurringPlanCanceled implements DomainEvent
{
    /**
     * @param  string|null  $canceledOn  As `Y-m-d`.
     */
    public function __construct(
        public int $recurringPlanId,
        public int $constituentId,
        public int $amountCents,
        public string $currency,
        public string $frequency,
        public string $status,
        public ?string $canceledOn,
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
            canceledOn: $plan->canceled_at?->toDateString(),
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::RecurringPlanCanceled;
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
            'canceled_on' => $this->canceledOn,
        ];
    }
}
