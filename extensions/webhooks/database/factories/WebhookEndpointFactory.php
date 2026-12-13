<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Database\Factories;

use App\Enums\DomainEventType;
use DonorOS\Webhooks\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebhookEndpoint>
 */
final class WebhookEndpointFactory extends Factory
{
    protected $model = WebhookEndpoint::class;

    public const string SECRET = 'whs_0123456789abcdef0123456789abcdef0123456789abcdef';

    /**
     * An active endpoint that receives posted gifts.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Automation',
            'url' => 'https://hooks.example.org/donoros',
            'events' => [DomainEventType::GiftPosted->value],
            'includes_contact' => false,
            'is_active' => true,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (WebhookEndpoint $endpoint): void {
            if (! isset($endpoint->getAttributes()['secret'])) {
                $endpoint->forceFill(['secret' => self::SECRET]);
            }
        });
    }

    public function paused(): static
    {
        return $this->state(['is_active' => false]);
    }

    /**
     * @param  list<DomainEventType>  $events
     */
    public function subscribedTo(array $events): static
    {
        return $this->state(['events' => array_map(fn (DomainEventType $event): string => $event->value, $events)]);
    }

    public function withContact(): static
    {
        return $this->state(['includes_contact' => true]);
    }
}
