<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Services;

use DonorOS\Webhooks\Contracts\HostResolver;
use ErrorException;

/**
 * Resolves a host name as the server's own resolver does.
 */
final class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];

        try {
            $records = dns_get_record($host, DNS_AAAA) ?: [];
        } catch (ErrorException) {
            // The lookup failed. What the system resolver answered stands.
            $records = [];
        }

        foreach ($records as $record) {
            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }
}
