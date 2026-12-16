<?php

declare(strict_types=1);

namespace DonorOS\AuthorizeNet\Services;

use SensitiveParameter;

/**
 * Checks that a webhook came from Authorize.net.
 *
 * Authorize.net signs the body of each notification with HMAC-SHA512 under
 * the account's Signature Key, and sends the result in `X-ANET-Signature`
 * as `sha512=` and 128 hexadecimal digits.
 */
final class SignatureVerifier
{
    public const string HEADER = 'X-ANET-Signature';

    /**
     * Whether the header holds the signature of this body. The two are
     * compared in constant time.
     */
    public function isValid(string $payload, ?string $header, #[SensitiveParameter] string $signatureKey): bool
    {
        if ($header === null || $signatureKey === '') {
            return false;
        }

        if (preg_match('/^(?:sha512=)?([0-9a-f]{128})$/i', trim($header), $matches) !== 1) {
            return false;
        }

        return hash_equals($this->digest($payload, $signatureKey), strtolower($matches[1]));
    }

    /**
     * The header Authorize.net sends for a body.
     */
    public function sign(string $payload, #[SensitiveParameter] string $signatureKey): string
    {
        return 'sha512='.strtoupper($this->digest($payload, $signatureKey));
    }

    private function digest(string $payload, #[SensitiveParameter] string $signatureKey): string
    {
        return hash_hmac('sha512', $payload, $signatureKey);
    }
}
