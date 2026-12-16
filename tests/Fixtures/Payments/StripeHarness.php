<?php

declare(strict_types=1);

namespace Tests\Fixtures\Payments;

use App\Services\Payments\StripePaymentGateway;
use Tests\Fixtures\FakeStripe;
use Tests\Fixtures\StripeEvents;

/**
 * Stripe for the conformance suite, with `FakeStripe` standing in for its
 * API.
 */
final class StripeHarness extends GatewayHarness
{
    private const string SECRET = 'sk_test_donoros';

    private FakeStripe $stripe;

    public function provider(): string
    {
        return StripePaymentGateway::PROVIDER;
    }

    public function connect(): void
    {
        $this->stripe = connectStripe(self::SECRET)->respond('GET /v1/balance', ['object' => 'balance']);
    }

    public function connectWithoutSigningSecret(): void
    {
        $this->stripe = connectStripe(self::SECRET, null)->respond('GET /v1/balance', ['object' => 'balance']);
    }

    public function secrets(): array
    {
        return [self::SECRET, StripeEvents::SECRET];
    }

    public function payment(int $amountCents, string $currency = 'USD'): GatewayDelivery
    {
        return $this->delivery('checkout.session.completed', StripeEvents::checkoutSession([
            'amount_total' => $amountCents,
            'currency' => strtolower($currency),
        ]), 'pi_1');
    }

    public function eventOfNoInterest(): GatewayDelivery
    {
        return $this->delivery('customer.created', ['id' => 'cus_1', 'object' => 'customer']);
    }

    public function outages(): array
    {
        $refused = ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided']];

        return [
            'no key is set' => function (): void {
                connectStripe('', null);
            },
            'Stripe refuses the key' => function () use ($refused): void {
                connectStripe(self::SECRET)
                    ->respond('GET /v1/balance', $refused, 401)
                    ->respond('POST /v1/checkout/sessions', $refused, 401);
            },
            'Stripe cannot be reached' => function (): void {
                connectStripe(self::SECRET)->goOffline();
            },
        ];
    }

    public function expectCheckout(): void
    {
        $this->stripe->respond('POST /v1/checkout/sessions', [
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_1',
        ]);
    }

    public function expectGivingLink(): void
    {
        $this->stripe->respond('POST /v1/payment_links', [
            'id' => 'plink_1',
            'object' => 'payment_link',
            'url' => 'https://donate.stripe.com/test_1',
        ]);
    }

    public function expectEventReadBack(GatewayDelivery $delivery): void
    {
        $this->stripe->respond("GET /v1/events/{$delivery->eventId}", json_decode($delivery->payload, true));
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function delivery(string $type, array $object, ?string $paymentId = null): GatewayDelivery
    {
        $payload = (string) json_encode(StripeEvents::event($type, $object));

        return new GatewayDelivery($payload, StripeEvents::signature($payload), 'evt_1', $type, $paymentId);
    }
}
