<?php

declare(strict_types=1);

namespace App\Services\Payments\Data;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Enums\RecurringFrequency;

/**
 * A gift a donor chose on a giving page of the demo, kept until the donor
 * completes it or turns back. It holds what a gateway would be given.
 */
final readonly class DemoCheckout
{
    /**
     * @param  array<string, string>  $metadata  What the payment carries: the fund, the campaign, and the donor's details.
     */
    public function __construct(
        public string $id,
        public int $amountCents,
        public string $currency,
        public string $description,
        public string $donorEmail,
        public string $successUrl,
        public string $cancelUrl,
        public ?RecurringFrequency $frequency,
        public array $metadata,
    ) {}

    public static function fromRequest(string $id, CheckoutRequest $request): self
    {
        return new self(
            id: $id,
            amountCents: $request->amountCents,
            currency: $request->currency,
            description: $request->description,
            donorEmail: $request->donorEmail,
            successUrl: $request->successUrl,
            cancelUrl: $request->cancelUrl,
            frequency: $request->frequency,
            metadata: [
                'fund_id' => (string) $request->fund->id,
                ...($request->campaign === null ? [] : ['campaign_id' => (string) $request->campaign->id]),
                ...$request->details->toMetadata(),
            ],
        );
    }

    /**
     * Read a checkout back from what `toArray()` gave. Null when it is not
     * one.
     */
    public static function fromArray(mixed $stored): ?self
    {
        if (! is_array($stored) || ! is_string($stored['id'] ?? null) || ! is_int($stored['amount_cents'] ?? null)) {
            return null;
        }

        $metadata = [];

        foreach ((array) ($stored['metadata'] ?? []) as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $metadata[$key] = $value;
            }
        }

        return new self(
            id: $stored['id'],
            amountCents: $stored['amount_cents'],
            currency: (string) ($stored['currency'] ?? ''),
            description: (string) ($stored['description'] ?? ''),
            donorEmail: (string) ($stored['donor_email'] ?? ''),
            successUrl: (string) ($stored['success_url'] ?? ''),
            cancelUrl: (string) ($stored['cancel_url'] ?? ''),
            frequency: RecurringFrequency::tryFrom((string) ($stored['frequency'] ?? '')),
            metadata: $metadata,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'description' => $this->description,
            'donor_email' => $this->donorEmail,
            'success_url' => $this->successUrl,
            'cancel_url' => $this->cancelUrl,
            'frequency' => $this->frequency?->value,
            'metadata' => $this->metadata,
        ];
    }
}
