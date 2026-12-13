<?php

declare(strict_types=1);

namespace DonorOS\Webhooks\Services;

/**
 * Signs a request so its receiver can tell that DonorOS sent it and that
 * nothing changed on the way.
 *
 * The signature is the HMAC-SHA256 of `<timestamp>.<body>` under the
 * endpoint's secret, sent as `v1=<hex>`. A receiver computes the same
 * value, compares the two in constant time, and refuses a timestamp more
 * than a few minutes old.
 */
final class Signer
{
    public const string VERSION = 'v1';

    public function sign(string $secret, int $timestamp, string $body): string
    {
        return self::VERSION.'='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /**
     * A new signing secret.
     */
    public function newSecret(): string
    {
        return 'whs_'.bin2hex(random_bytes(24));
    }
}
