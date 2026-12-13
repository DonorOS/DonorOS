<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Actions;

use App\Contracts\Extensions\PublicDemo;
use App\Enums\DomainEventType;
use DonorOS\Webhooks\Actions\Data\EndpointData;
use DonorOS\Webhooks\Models\WebhookEndpoint;

/**
 * Gives a public demo one endpoint to look at, with a test event in its
 * delivery log.
 *
 * It is added only where demo mode is on, where nothing is sent to it.
 * Anywhere else an endpoint would be sent real events, so none is made.
 */
final class SeedDemoEndpointAction
{
    public const string NAME = 'Sample receiver';

    public const string URL = 'https://example.org/hooks/donoros';

    public function __construct(
        private readonly PublicDemo $demo,
        private readonly ManageEndpointsAction $endpoints,
        private readonly QueueDeliveriesAction $deliveries,
    ) {}

    public function handle(): ?WebhookEndpoint
    {
        if (! $this->demo->isEnabled() || WebhookEndpoint::query()->where('name', self::NAME)->exists()) {
            return null;
        }

        $endpoint = $this->endpoints->create(new EndpointData(
            name: self::NAME,
            url: self::URL,
            events: [
                DomainEventType::GiftPosted,
                DomainEventType::GiftReversed,
                DomainEventType::ReceiptIssued,
                DomainEventType::ConstituentCreated,
            ],
        ));

        $this->deliveries->test($endpoint);

        return $endpoint;
    }
}
