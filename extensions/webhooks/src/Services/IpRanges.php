<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Services;

/**
 * Says what kind of network an IP address belongs to.
 *
 * A webhook may go to a public address. A private address is one on a
 * network of the operator's own, which they may choose to admit. A reserved
 * address is never sent to: link-local, which holds the metadata services
 * of cloud hosts, and the ranges set aside for other uses.
 */
final class IpRanges
{
    public const string PUBLIC = 'public';

    public const string PRIVATE = 'private';

    public const string RESERVED = 'reserved';

    /**
     * Ranges that are not public, and whether each is private.
     *
     * @var list<array{string, bool}>
     */
    private const array RANGES = [
        // IPv4
        ['0.0.0.0/8', false],
        ['10.0.0.0/8', true],
        ['100.64.0.0/10', true],
        ['127.0.0.0/8', true],
        ['169.254.0.0/16', false],
        ['172.16.0.0/12', true],
        ['192.0.0.0/24', false],
        ['192.0.2.0/24', false],
        ['192.88.99.0/24', false],
        ['192.168.0.0/16', true],
        ['198.18.0.0/15', false],
        ['198.51.100.0/24', false],
        ['203.0.113.0/24', false],
        ['224.0.0.0/4', false],
        ['240.0.0.0/4', false],
        // IPv6
        ['::/128', false],
        ['::1/128', true],
        ['64:ff9b:1::/48', false],
        ['100::/64', false],
        ['2001::/23', false],
        ['2001:db8::/32', false],
        ['2002::/16', false],
        ['fc00::/7', true],
        ['fe80::/10', false],
        ['ff00::/8', false],
    ];

    /**
     * IPv6 ranges that wrap an IPv4 address in their last four bytes. The
     * address inside decides.
     *
     * @var list<string>
     */
    private const array WRAPPING = [
        '::ffff:0:0/96',
        '64:ff9b::/96',
    ];

    /**
     * One of `PUBLIC`, `PRIVATE`, or `RESERVED`. Anything that is not an
     * IP address is reserved.
     */
    public function classify(string $address): string
    {
        $packed = inet_pton($address);

        if ($packed === false) {
            return self::RESERVED;
        }

        foreach (self::WRAPPING as $range) {
            if ($this->contains($range, $packed)) {
                return $this->classify((string) inet_ntop(substr($packed, -4)));
            }
        }

        foreach (self::RANGES as [$range, $isPrivate]) {
            if ($this->contains($range, $packed)) {
                return $isPrivate ? self::PRIVATE : self::RESERVED;
            }
        }

        return self::PUBLIC;
    }

    private function contains(string $range, string $packed): bool
    {
        [$network, $bits] = explode('/', $range);
        $network = (string) inet_pton($network);
        $bits = (int) $bits;

        if (strlen($network) !== strlen($packed)) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if (substr($network, 0, $bytes) !== substr($packed, 0, $bytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $remainder) & 0xFF;

        return (ord($network[$bytes]) & $mask) === (ord($packed[$bytes]) & $mask);
    }
}
