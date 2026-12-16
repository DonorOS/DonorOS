<?php

declare(strict_types=1);

namespace Tests\Fixtures\Payments;

use App\Contracts\Payments\Data\CheckoutRequest;
use App\Models\Fund;
use App\Services\Payments\Data\DemoCheckout;
use App\Services\Payments\DemoPaymentGateway;
use Illuminate\Support\Str;

/**
 * The demo gateway for the conformance suite. It is registered only on a
 * public demo, so a test file that uses this harness boots as one.
 *
 * The gateway signs with the application key, and reaches no provider: it
 * has no outage to arrange.
 */
final class DemoGatewayHarness extends GatewayHarness
{
    private string $key = '';

    public function provider(): string
    {
        return DemoPaymentGateway::PROVIDER;
    }

    public function connect(): void
    {
        $this->key = (string) config('app.key');
    }

    public function connectWithoutSigningSecret(): void
    {
        config(['app.key' => '']);
    }

    public function secrets(): array
    {
        return [$this->key];
    }

    public function payment(int $amountCents, string $currency = 'USD'): GatewayDelivery
    {
        $checkout = DemoCheckout::fromRequest('cs_'.Str::lower(Str::random(40)), new CheckoutRequest(
            amountCents: $amountCents,
            currency: $currency,
            description: 'A gift to the General Fund',
            donorEmail: 'ada@example.org',
            successUrl: url('/give/thanks'),
            cancelUrl: url('/give'),
            fund: Fund::factory()->create(),
        ));
        $event = app(DemoPaymentGateway::class)->completionEvent($checkout);

        return new GatewayDelivery(
            payload: $event['payload'],
            signature: $event['signature'],
            eventId: 'evt_'.$checkout->id,
            type: DemoPaymentGateway::PAYMENT_SUCCEEDED,
            paymentId: 'demo_pay_'.$checkout->id,
        );
    }

    public function eventOfNoInterest(): GatewayDelivery
    {
        $payload = (string) json_encode([
            'id' => 'evt_expired',
            'type' => 'checkout.expired',
            'created' => now()->getTimestamp(),
            'data' => ['id' => 'cs_expired'],
        ]);

        return new GatewayDelivery($payload, hash_hmac('sha256', $payload, $this->key), 'evt_expired', 'checkout.expired');
    }
}
