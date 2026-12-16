<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\RecurringFrequency;
use App\Enums\RecurringPlanStatus;
use App\Models\Constituent;
use App\Models\RecurringPlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringPlan>
 */
class RecurringPlanFactory extends Factory
{
    /**
     * Define the model's default state: an active monthly card subscription.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'constituent_id' => Constituent::factory(),
            'amount_cents' => 2_500,
            'currency' => 'USD',
            'frequency' => RecurringFrequency::Monthly,
            'status' => RecurringPlanStatus::Active,
            'payment_method' => PaymentMethod::Card,
            'processor' => 'stripe',
            'processor_subscription_id' => 'sub_'.fake()->unique()->regexify('[A-Za-z0-9]{14}'),
            'started_on' => now()->subYear()->format('Y-m-d'),
            'next_charge_on' => now()->addMonth()->format('Y-m-d'),
        ];
    }

    /**
     * The latest charge failed and the processor is still retrying.
     */
    public function pastDue(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RecurringPlanStatus::PastDue,
            'failure_count' => 1,
            'last_failed_at' => now(),
            'last_failure_reason' => 'card_declined',
        ]);
    }

    /**
     * Retries are exhausted and the donor needs to be contacted.
     */
    public function failed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RecurringPlanStatus::Failed,
            'failure_count' => 4,
            'last_failed_at' => now(),
            'last_failure_reason' => 'expired_card',
            'next_charge_on' => null,
        ]);
    }

    /**
     * Paid by a card that expires in the month of the given day.
     */
    public function cardExpires(string $on): static
    {
        return $this->state(fn (array $attributes) => [
            'payment_method' => PaymentMethod::Card,
            'payment_method_expires_on' => CarbonImmutable::parse($on)->endOfMonth()->format('Y-m-d'),
        ]);
    }

    public function canceled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => RecurringPlanStatus::Canceled,
            'canceled_at' => now(),
            'next_charge_on' => null,
        ]);
    }

    /**
     * An expectation with no processor, such as a donor who mails a check each month.
     */
    public function withoutProcessor(): static
    {
        return $this->state(fn (array $attributes) => [
            'payment_method' => PaymentMethod::Check,
            'processor' => null,
            'processor_subscription_id' => null,
        ]);
    }
}
