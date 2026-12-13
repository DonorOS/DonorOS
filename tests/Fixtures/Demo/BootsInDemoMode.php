<?php

declare(strict_types=1);

namespace Tests\Fixtures\Demo;

/**
 * Boots the application as a public demo: with DONOROS_DEMO_MODE on while
 * the configuration is read and the providers are registered.
 *
 * phpunit.xml sets the variable for the whole run. A variable that is first
 * read from .env is read from it again on every boot, which would replace
 * the value set here.
 */
trait BootsInDemoMode
{
    private const string VARIABLE = 'DONOROS_DEMO_MODE';

    public function createApplication()
    {
        $env = $_ENV[self::VARIABLE] ?? null;
        $server = $_SERVER[self::VARIABLE] ?? null;
        $process = getenv(self::VARIABLE);

        $_ENV[self::VARIABLE] = $_SERVER[self::VARIABLE] = 'true';
        putenv(self::VARIABLE.'=true');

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
