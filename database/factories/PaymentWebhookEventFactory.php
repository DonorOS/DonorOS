<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\WebhookEventStatus;
use App\Models\PaymentWebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentWebhookEvent>
 */
class PaymentWebhookEventFactory extends Factory
{
    /**
     * An event that was received and has not been worked yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'provider' => 'stripe',
            'external_event_id' => 'evt_'.fake()->unique()->regexify('[A-Za-z0-9]{24}'),
            'type' => 'payment_intent.succeeded',
            'livemode' => false,
            'status' => WebhookEventStatus::Received,
            'payload_hash' => hash('sha256', fake()->uuid()),
            'attempts' => 0,
            'received_at' => now(),
        ];
    }

    public function processed(string $summary = 'Recorded a gift.'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => WebhookEventStatus::Processed,
            'summary' => $summary,
            'attempts' => 1,
            'processed_at' => now(),
        ]);
    }

    public function skipped(string $summary = 'DonorOS does not act on this event.'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => WebhookEventStatus::Skipped,
            'summary' => $summary,
            'attempts' => 1,
            'processed_at' => now(),
        ]);
    }

    public function failed(string $error = 'Choose a default fund in Settings.'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => WebhookEventStatus::Failed,
            'error' => $error,
            'attempts' => 1,
        ]);
    }
}
