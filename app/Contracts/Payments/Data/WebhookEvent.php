<?php

declare(strict_types=1);

namespace App\Contracts\Payments\Data;

use Carbon\CarbonImmutable;

/**
 * An event a gateway delivered, after its signature was verified, or one
 * read back from the gateway by its identifier.
 */
final readonly class WebhookEvent
{
    /**
     * @param  string  $id  The gateway's identifier for the event. A second delivery carries the same one.
     * @param  array<string, mixed>  $object  The object the event is about, as the gateway sent it.
     * @param  string  $payloadHash  SHA-256 of the body that was delivered.
     */
    public function __construct(
        public string $provider,
        public string $id,
        public string $type,
        public bool $livemode,
        public CarbonImmutable $occurredAt,
        public array $object,
        public string $payloadHash,
    ) {}
}
