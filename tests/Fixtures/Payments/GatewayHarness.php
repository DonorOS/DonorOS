<?php

declare(strict_types=1);

namespace Tests\Fixtures\Payments;

use Closure;

/**
 * What a gateway's tests hand `GatewayConformance`: a way to connect the
 * driver as an operator would, and the events its provider sends.
 *
 * The suite asks `PaymentGatewayManager` for the driver by `provider()`, as
 * the application does. A harness therefore arranges what the driver reads,
 * such as its configuration, and does not build the driver for the suite.
 *
 * A harness reaches no network. It prepares a stand-in for the provider,
 * and the methods that begin with `expect` prepare the stand-in's answers
 * for a request the suite is about to make.
 */
abstract class GatewayHarness
{
    /**
     * The name the driver is registered under.
     */
    abstract public function provider(): string;

    /**
     * Connect the gateway with everything set, and prepare its provider to
     * answer a test of the connection.
     */
    abstract public function connect(): void;

    /**
     * Connect the gateway with everything set but the secret its webhooks
     * are verified with.
     */
    abstract public function connectWithoutSigningSecret(): void;

    /**
     * Every secret `connect()` set. The suite fails when one is shown.
     *
     * @return list<string>
     */
    abstract public function secrets(): array;

    /**
     * A one-time payment of this amount as the provider reports it, signed,
     * from a donor DonorOS has not seen, with the provider prepared for
     * whatever the driver asks while it reads the event.
     *
     * Two calls with different amounts give bodies that differ, so the
     * signature of one does not verify the other.
     */
    abstract public function payment(int $amountCents, string $currency = 'USD'): GatewayDelivery;

    /**
     * A signed event that the driver has nothing to record for.
     */
    abstract public function eventOfNoInterest(): GatewayDelivery;

    /**
     * Each way the provider can fail to answer, by a few words that name it.
     * A closure puts the gateway in that state.
     *
     * @return array<string, Closure(): void>
     */
    public function outages(): array
    {
        return [];
    }

    /**
     * Prepare the provider for a checkout that is about to be started.
     */
    public function expectCheckout(): void {}

    /**
     * Prepare the provider for a giving link that is about to be made.
     */
    public function expectGivingLink(): void {}

    /**
     * Prepare the provider to give an event back when asked for it by its
     * identifier.
     */
    public function expectEventReadBack(GatewayDelivery $delivery): void {}
}
