<?php

declare(strict_types=1);

namespace App\Services\Assistant;

use App\Services\Assistant\Drivers\AssistantDriver;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * The AI providers the assistant can ask, by the name each is chosen by in
 * `DONOROS_ASSISTANT_PROVIDER` (RFC 004, section 4). A driver is registered
 * with `extend()`, as `AssistantServiceProvider` registers the core's two.
 */
#[Singleton]
final class AssistantDrivers
{
    /**
     * @var array<string, Closure(Container): AssistantDriver>
     */
    private array $drivers = [];

    public function __construct(
        private readonly Container $container,
        private readonly Repository $config,
    ) {}

    /**
     * Register a provider under a name. A name registered again replaces
     * the driver that had it.
     *
     * @param  Closure(Container): AssistantDriver  $driver
     */
    public function extend(string $provider, Closure $driver): void
    {
        $this->drivers[$provider] = $driver;
    }

    /**
     * @return list<string>
     */
    public function providers(): array
    {
        return array_keys($this->drivers);
    }

    /**
     * The provider this installation asks.
     *
     * @throws InvalidArgumentException When the one chosen is not registered.
     */
    public function current(): AssistantDriver
    {
        $provider = (string) $this->config->get('donoros.assistant.provider');
        $driver = $this->drivers[$provider] ?? throw new InvalidArgumentException(
            "DONOROS_ASSISTANT_PROVIDER names \"{$provider}\". It can be ".implode(' or ', $this->providers()).'.',
        );

        return $driver($this->container);
    }
}
