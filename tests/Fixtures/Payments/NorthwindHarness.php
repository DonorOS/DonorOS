<?php

declare(strict_types=1);

namespace Tests\Fixtures\Payments;

use Tests\Fixtures\FakeGateway;

/**
 * Northwind Pay for the conformance suite: a gateway registered from
 * outside the core, as an extension's is.
 */
final class NorthwindHarness extends GatewayHarness
{
    public function provider(): string
    {
        return FakeGateway::PROVIDER;
    }

    public function connect(): void
    {
        chooseNorthwind();
    }

    public function connectWithoutSigningSecret(): void
    {
        chooseNorthwind(hasSigningSecret: false);
    }

    public function secrets(): array
    {
        return [FakeGateway::SECRET];
    }

    public function payment(int $amountCents, string $currency = 'USD'): GatewayDelivery
    {
        return NorthwindEvents::delivery(FakeGateway::PAYMENT_COMPLETED, NorthwindEvents::payment([
            'amount_cents' => $amountCents,
            'currency' => $currency,
        ]));
    }

    public function eventOfNoInterest(): GatewayDelivery
    {
        return NorthwindEvents::delivery('customer.updated', ['customer_id' => 'nwcus_1']);
    }

    public function outages(): array
    {
        return [
            'Northwind Pay cannot be reached' => function (): void {
                chooseNorthwind()->goOffline();
            },
        ];
    }
}
