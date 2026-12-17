<?php

declare(strict_types=1);

namespace App\Events;

use App\Contracts\Events\DomainEvent;
use App\Enums\DomainEventType;
use App\Models\RecurringPlan;

/**
 * A payment on a recurring plan has failed. The plan is past due while the
 * gateway will try that payment again, and failed once it will not.
 */
final readonly class RecurringPlanPaymentFailed implements DomainEvent
{
    /**
     * @param  bool  $willRetry  Whether the gateway has scheduled another attempt.
     */
    public function __construct(
        public int $recurringPlanId,
        public int $constituentId,
        public int $amountCents,
        public string $currency,
        public string $frequency,
        public string $status,
        public int $failureCount,
        public bool $willRetry,
    ) {}

    public static function from(RecurringPlan $plan, bool $willRetry): self
    {
        return new self(
            recurringPlanId: $plan->id,
            constituentId: $plan->constituent_id,
            amountCents: $plan->amount_cents,
            currency: $plan->currency,
            frequency: $plan->frequency->value,
            status: $plan->status->value,
            failureCount: $plan->failure_count,
            willRetry: $willRetry,
        );
    }

    public function type(): DomainEventType
    {
        return DomainEventType::RecurringPlanPaymentFailed;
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
            'failure_count' => $this->failureCount,
            'will_retry' => $this->willRetry,
        ];
    }
}
