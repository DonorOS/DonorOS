<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Actions\Data;

use App\Enums\DomainEventType;

/**
 * What is needed to create or change an endpoint.
 */
final readonly class EndpointData
{
    /**
     * @param  list<DomainEventType>  $events  The events the endpoint receives.
     * @param  bool  $includesContact  Whether an event carries the constituent's name and email address.
     */
    public function __construct(
        public string $name,
        public string $url,
        public array $events,
        public bool $includesContact = false,
    ) {}
}
