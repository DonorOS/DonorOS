<?php

declare(strict_types=1);

namespace Tests\Fixtures\Demo;

use Tests\Fixtures\Environment;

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
        return Environment::during([self::VARIABLE => 'true'], fn () => parent::createApplication());
    }
}
