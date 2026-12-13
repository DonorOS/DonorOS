<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Database\Factories;

use App\Enums\DomainEventType;
use DonorOS\Webhooks\Enums\DeliveryStatus;
use DonorOS\Webhooks\Models\WebhookDelivery;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookDelivery>
 */
final class WebhookDeliveryFactory extends Factory
{
    protected $model = WebhookDelivery::class;

    /**
     * A delivery of a posted gift that has not been attempted yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'endpoint_id' => WebhookEndpoint::factory(),
            'event' => DomainEventType::GiftPosted->value,
            'payload' => ['gift_id' => 1, 'constituent_id' => 1, 'amount_cents' => 5_000, 'currency' => 'USD'],
            'is_test' => false,
        ];
    }

    public function delivered(): static
    {
        return $this->afterMaking(fn (WebhookDelivery $delivery) => $delivery->forceFill([
            'status' => DeliveryStatus::Delivered,
            'attempts' => 1,
            'response_status' => 200,
            'duration_ms' => 120,
            'last_attempt_at' => now(),
            'delivered_at' => now(),
        ]));
    }

    /**
     * A delivery that a public demo recorded without sending it.
     */
    public function simulated(): static
    {
        return $this->afterMaking(fn (WebhookDelivery $delivery) => $delivery->forceFill([
            'status' => DeliveryStatus::Delivered,
            'attempts' => 1,
            'last_attempt_at' => now(),
            'delivered_at' => now(),
        ]));
    }

    public function failed(int $attempts = 6): static
    {
        return $this->afterMaking(fn (WebhookDelivery $delivery) => $delivery->forceFill([
            'status' => DeliveryStatus::Failed,
            'attempts' => $attempts,
            'response_status' => 500,
            'duration_ms' => 80,
            'error' => 'The receiver answered 500.',
            'last_attempt_at' => now(),
        ]));
    }
}
