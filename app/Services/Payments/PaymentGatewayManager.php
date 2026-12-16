<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Payments\PaymentGateway;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

/**
 * The payment gateways DonorOS can receive from, by the name each is
 * stored under.
 *
 * A driver is registered with `extend()`. The core registers Stripe that
 * way, and an extension registers its own the same way. The name is the
 * gateway's `provider()`: it is stored with each gift and ends the
 * gateway's webhook address. This class names no driver: which one the
 * giving pages use is a setting.
 */
#[Singleton]
final class PaymentGatewayManager
{
    /**
     * Names no gateway can take, because a record's external references
     * already keep something else under them: `legacy_import` is where an
     * imported record keeps the identifier it had before.
     */
    private const array RESERVED = ['legacy_import'];

    /**
     * @var array<string, Closure(Container): PaymentGateway>
     */
    private array $drivers = [];

    public function __construct(
        private readonly Container $container,
        private readonly Repository $config,
    ) {}

    /**
     * Register a gateway under a name. A name registered again replaces the
     * driver that had it.
     *
     * @param  Closure(Container): PaymentGateway  $driver
     *
     * @throws InvalidArgumentException
     */
    public function extend(string $provider, Closure $driver): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $provider) !== 1) {
            throw new InvalidArgumentException(
                "A gateway's name holds up to 32 lowercase letters, digits, and underscores, and starts with a letter. [{$provider}] does not.",
            );
        }

        if (in_array($provider, self::RESERVED, true)) {
            throw new InvalidArgumentException(
                "[{$provider}] is the name imported records keep their earlier identifiers under. Register the gateway under another.",
            );
        }

        $this->drivers[$provider] = $driver;
    }

    /**
     * The names gateways are registered under.
     *
     * @return list<string>
     */
    public function providers(): array
    {
        return array_keys($this->drivers);
    }

    /**
     * @throws LogicException When a driver answers to another name than the one it was registered under.
     */
    public function find(string $provider): ?PaymentGateway
    {
        $driver = $this->drivers[$provider] ?? null;

        if ($driver === null) {
            return null;
        }

        $gateway = $driver($this->container);

        if ($gateway->provider() !== $provider) {
            throw new LogicException(
                "The gateway registered as [{$provider}] answers to [{$gateway->provider()}]. Register it under the name it stores gifts with.",
            );
        }

        return $gateway;
    }

    /**
     * The gateway the giving pages hand a donor to.
     *
     * @throws InvalidArgumentException When no gateway is chosen, or the one chosen is not registered.
     */
    public function default(): PaymentGateway
    {
        $provider = $this->config->get('donoros.payments.gateway');

        if (! is_string($provider) || $provider === '') {
            throw new InvalidArgumentException('No payment gateway is chosen. Set DONOROS_PAYMENT_GATEWAY to the name of one.');
        }

        return $this->find($provider)
            ?? throw new InvalidArgumentException("No payment gateway is registered as [{$provider}]. Check DONOROS_PAYMENT_GATEWAY.");
    }

    /**
     * The address a gateway sends its events to.
     */
    public function webhookUrl(PaymentGateway $gateway): string
    {
        return route('webhooks.payments', ['provider' => $gateway->provider()]);
    }
}
