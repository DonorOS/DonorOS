<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Contracts;

/**
 * Finds the addresses a host name stands for. The address guard asks
 * through this, so a test can answer for the network.
 */
interface HostResolver
{
    /**
     * Every IPv4 and IPv6 address the host resolves to. Empty when it
     * resolves to none.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
