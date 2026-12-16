<?php

declare(strict_types=1);

use DonorOS\AuthorizeNet\AuthorizeNetGateway;
use DonorOS\AuthorizeNet\Models\Checkout;
use DonorOS\AuthorizeNet\Services\EventInterpreter;
use DonorOS\AuthorizeNet\Testing\AuthorizeNetEvents;
use DonorOS\AuthorizeNet\Testing\FakeAuthorizeNet;
use Tests\Fixtures\Payments\GatewayConformance;
use Tests\Fixtures\Payments\GatewayDelivery;
use Tests\Fixtures\Payments\GatewayHarness;

/*
 * Authorize.net passes the suite every gateway passes, with
 * `FakeAuthorizeNet` standing in for its API.
 */

GatewayConformance::describe('Authorize.net', fn (): GatewayHarness => new class extends GatewayHarness
{
    private FakeAuthorizeNet $authorizeNet;

    public function provider(): string
    {
        return AuthorizeNetGateway::PROVIDER;
    }

    public function connect(): void
    {
        $this->authorizeNet = FakeAuthorizeNet::install();
    }

    public function connectWithoutSigningSecret(): void
    {
        FakeAuthorizeNet::connect(signatureKey: '');
    }

    public function secrets(): array
    {
        return [FakeAuthorizeNet::LOGIN_ID, FakeAuthorizeNet::TRANSACTION_KEY, FakeAuthorizeNet::SIGNATURE_KEY];
    }

    /**
     * A payment DonorOS started: a checkout that waits for it, and the
     * transaction Authorize.net reports for the checkout's invoice number.
     */
    public function payment(int $amountCents, string $currency = 'USD'): GatewayDelivery
    {
        $transactionId = (string) (60_000_000_000 + $amountCents);
        $checkout = Checkout::factory()->create(['amount_cents' => $amountCents, 'currency' => $currency]);

        $this->authorizeNet->transaction($transactionId, [
            'invoiceNumber' => $checkout->reference,
            'authAmount' => sprintf('%d.%02d', intdiv($amountCents, 100), $amountCents % 100),
        ]);

        return $this->delivery(AuthorizeNetEvents::payment(EventInterpreter::PAID, $transactionId), $transactionId);
    }

    public function eventOfNoInterest(): GatewayDelivery
    {
        return $this->delivery([
            'notificationId' => '7201c905-b01a-4b0f-b2d7-b4d2e3a1c5f6',
            'eventType' => 'net.authorize.customer.created',
            'eventDate' => '2026-12-16T15:04:05.1234567Z',
            'webhookId' => 'f0e1d2c3-b4a5-4697-8879-6a5b4c3d2e1f',
            'payload' => ['merchantCustomerId' => 'cust457', 'description' => 'A customer', 'entityName' => 'customerProfile', 'id' => '394'],
        ]);
    }

    public function outages(): array
    {
        return [
            'no credentials are set' => function (): void {
                FakeAuthorizeNet::connect(loginId: '', transactionKey: '');
            },
            'the environment is not one Authorize.net has' => function (): void {
                FakeAuthorizeNet::connect(environment: 'staging');
            },
            'Authorize.net refuses the credentials' => function (): void {
                FakeAuthorizeNet::connect(transactionKey: 'another-transaction-key');
            },
            'Authorize.net cannot be reached' => function (): void {
                FakeAuthorizeNet::connect();
                $this->authorizeNet->goOffline();
            },
            'Authorize.net answers with an error' => function (): void {
                $this->authorizeNet->goOffline(false)->failWith(503);
            },
            'Authorize.net answers with something that is not XML' => function (): void {
                $this->authorizeNet->failWith(null)
                    ->respondWithText('getMerchantDetailsRequest', '<html><body>Bad gateway</body></html')
                    ->respondWithText('getHostedPaymentPageRequest', 'Bad gateway');
            },
        ];
    }

    public function expectCheckout(): void
    {
        $this->authorizeNet->hostedPage();
    }

    public function expectEventReadBack(GatewayDelivery $delivery): void
    {
        $this->authorizeNet->notification(json_decode($delivery->payload, true));
    }

    /**
     * @param  array<string, mixed>  $notification
     */
    private function delivery(array $notification, ?string $paymentId = null): GatewayDelivery
    {
        $body = AuthorizeNetEvents::body($notification);

        return new GatewayDelivery($body, AuthorizeNetEvents::signature($body), AuthorizeNetEvents::eventId($notification), $notification['eventType'], $paymentId);
    }
});
