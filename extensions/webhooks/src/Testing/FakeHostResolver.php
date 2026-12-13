<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Testing;

use DonorOS\Webhooks\Contracts\HostResolver;
use Illuminate\Support\Facades\Http;

/**
 * Answers for the network in a test. A host that is not listed resolves to
 * one public address, so a test names only the hosts it is about.
 */
final class FakeHostResolver implements HostResolver
{
    public const string PUBLIC_ADDRESS = '93.184.216.34';

    /**
     * @param  array<string, list<string>>  $hosts
     */
    public function __construct(
        private array $hosts = [],
    ) {}

    /**
     * Keep a test off the network: host names resolve as the test says, and
     * a request no test prepared an answer for fails it.
     */
    public static function install(): self
    {
        $resolver = new self;

        app()->instance(HostResolver::class, $resolver);
        Http::preventStrayRequests();

        return $resolver;
    }

    /**
     * @param  list<string>  $addresses
     */
    public function point(string $host, array $addresses): void
    {
        $this->hosts[$host] = $addresses;
    }

    public function resolve(string $host): array
    {
        return $this->hosts[$host] ?? [self::PUBLIC_ADDRESS];
    }
}
