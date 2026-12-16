<?php

declare(strict_types=1);

namespace Tests\Fixtures\Payments;

/**
 * One event as a provider posts it to `/webhooks/{provider}`: the body, and
 * the value of the signature header.
 */
final readonly class GatewayDelivery
{
    /**
     * @param  string  $payload  The body, byte for byte as the provider sends it.
     * @param  string|null  $signature  What the provider puts in the driver's signature header. Null sends no header.
     * @param  string  $eventId  The provider's identifier for the event.
     * @param  string  $type  The provider's name for the event.
     * @param  string|null  $paymentId  The identifier a gift for the payment is recorded under, when the event reports one.
     */
    public function __construct(
        public string $payload,
        public ?string $signature,
        public string $eventId,
        public string $type,
        public ?string $paymentId = null,
    ) {}

    /**
     * The same body under another signature, or under none.
     */
    public function signedAs(?string $signature): self
    {
        return new self($this->payload, $signature, $this->eventId, $this->type, $this->paymentId);
    }
}
