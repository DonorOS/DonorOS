<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

/**
 * Boots the application as an installation that enables no extension: with
 * DONOROS_ENABLED_EXTENSIONS empty while the configuration is read and the
 * providers are registered.
 */
trait BootsWithExtensionsDisabled
{
    private const string VARIABLE = 'DONOROS_ENABLED_EXTENSIONS';

    public function createApplication()
    {
        $env = $_ENV[self::VARIABLE] ?? null;
        $server = $_SERVER[self::VARIABLE] ?? null;
        $process = getenv(self::VARIABLE);

        $_ENV[self::VARIABLE] = $_SERVER[self::VARIABLE] = '';
        putenv(self::VARIABLE.'=');

        try {
            return parent::createApplication();
        } finally {
            if ($env === null) {
                unset($_ENV[self::VARIABLE]);
            } else {
                $_ENV[self::VARIABLE] = $env;
            }

            if ($server === null) {
                unset($_SERVER[self::VARIABLE]);
            } else {
                $_SERVER[self::VARIABLE] = $server;
            }

            putenv($process === false ? self::VARIABLE : self::VARIABLE.'='.$process);
        }
    }
}
