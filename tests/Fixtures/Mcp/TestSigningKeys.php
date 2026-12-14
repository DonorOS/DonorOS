<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use phpseclib4\Crypt\RSA;

/**
 * A key pair for Passport to sign tests' tokens with, generated once for
 * the whole run and never written to disk. Tests of the key store itself
 * clear it to see what an installation without one does.
 */
final class TestSigningKeys
{
    /**
     * @var array{string, string}|null
     */
    private static ?array $pair = null;

    public static function install(): void
    {
        [$private, $public] = self::$pair ??= self::generate();

        config(['passport.private_key' => $private, 'passport.public_key' => $public]);
    }

    /**
     * @return array{string, string}
     */
    private static function generate(): array
    {
        $key = RSA::createKey(2048);

        return [(string) $key, (string) $key->getPublicKey()];
    }
}
