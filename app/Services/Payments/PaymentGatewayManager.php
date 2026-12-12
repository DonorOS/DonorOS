<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use Illuminate\Contracts\Container\Container;

/**
 * The payment gateways DonorOS can receive from, by the name each is
 * stored under. A new driver is added here.
 */
final class PaymentGatewayManager
{
    public function __construct(
        private readonly Container $container,
    ) {}

    public function find(string $provider): ?PaymentGateway
    {
        return match ($provider) {
            StripePaymentGateway::PROVIDER => $this->container->make(StripePaymentGateway::class),
            default => null,
        };
    }

    public function default(): PaymentGateway
    {
        return $this->container->make(StripePaymentGateway::class);
    }

    /**
     * The address a gateway sends its events to.
     */
    public function webhookUrl(PaymentGateway $gateway): string
    {
        return route('webhooks.payments', ['provider' => $gateway->provider()]);
    }
}
