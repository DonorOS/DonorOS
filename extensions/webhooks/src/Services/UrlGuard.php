<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Services;

use App\Contracts\Extensions\PublicDemo;
use App\Exceptions\InvariantViolationException;
use DonorOS\Webhooks\Contracts\HostResolver;
use DonorOS\Webhooks\Services\Data\WebhookTarget;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;

/**
 * Decides whether a request may be sent to an address.
 *
 * A webhook is a request the server makes to an address someone typed. Left
 * unchecked, it could be pointed at the server itself, at its private
 * network, or at a cloud host's metadata service. The guard is asked when
 * an endpoint is saved and again each time a request is sent, and the
 * request goes only to the addresses the guard saw.
 *
 * A public demo sends no request, so there a host name is checked as it is
 * written and is not looked up.
 */
final class UrlGuard
{
    public function __construct(
        private readonly HostResolver $resolver,
        private readonly IpRanges $ranges,
        private readonly Repository $config,
        private readonly Application $app,
        private readonly PublicDemo $demo,
    ) {}

    /**
     * @throws InvariantViolationException
     */
    public function check(string $url): WebhookTarget
    {
        $url = trim($url);

        // Spaces, control characters, and backslashes are read differently
        // by different parsers, so an address that holds one is refused.
        $parts = preg_match('/[\s\\\\\x00-\x1F\x7F]/', $url) === 1 ? false : parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvariantViolationException('Enter a full address, such as https://example.org/hooks/donoros.');
        }

        $scheme = strtolower($parts['scheme']);

        if ($scheme !== 'https' && ($scheme !== 'http' || $this->requiresHttps())) {
            throw new InvariantViolationException($this->requiresHttps()
                ? 'The address must begin with https://.'
                : 'The address must begin with https:// or http://.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvariantViolationException('The address cannot carry a user name or password.');
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $isAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;

        if (! $isAddress && ! $this->isHostName($host)) {
            throw new InvariantViolationException('Enter a full address, such as https://example.org/hooks/donoros.');
        }

        // A demo sends nothing, so it looks no host up.
        $isLookedUp = ! $this->demo->isEnabled();
        $addresses = match (true) {
            $isAddress => [$host],
            $isLookedUp => $this->resolver->resolve($host),
            default => [],
        };

        if ($addresses === [] && $isLookedUp) {
            throw new InvariantViolationException("The host {$host} could not be found.");
        }

        foreach ($addresses as $address) {
            if (! $this->mayReach($address)) {
                throw new InvariantViolationException(
                    "The host {$host} is on a private or reserved network, which DonorOS does not send to.",
                );
            }
        }

        return new WebhookTarget(
            url: $url,
            host: $host,
            port: $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
            addresses: $addresses,
        );
    }

    /**
     * Whether the host is a plain name. A name written in anything but
     * letters, digits, hyphens, and dots is refused, and so is one whose
     * last label is a number: some clients read `127.1`, `0x7f.0.0.1`, or
     * `2130706433` as an IP address, and the check must read an address as
     * the client that sends the request does.
     */
    private function isHostName(string $host): bool
    {
        if (preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?\.?$/', $host) !== 1) {
            return false;
        }

        $labels = explode('.', rtrim($host, '.'));

        return preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', (string) end($labels)) !== 1;
    }

    private function mayReach(string $address): bool
    {
        return match ($this->ranges->classify($address)) {
            IpRanges::PUBLIC => true,
            IpRanges::PRIVATE => (bool) $this->config->get('donoros-webhooks.allow_private_network', false),
            default => false,
        };
    }

    private function requiresHttps(): bool
    {
        $configured = $this->config->get('donoros-webhooks.require_https');

        // Unset, or passed through empty, means the default.
        return $configured === null || $configured === ''
            ? $this->app->isProduction()
            : filter_var($configured, FILTER_VALIDATE_BOOLEAN);
    }
}
