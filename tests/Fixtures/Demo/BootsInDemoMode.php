<?php

declare(strict_types=1);

namespace Tests\Fixtures\Demo;

use App\Services\Demo\DemoActivityLog;
use Tests\Fixtures\Environment;

/**
 * Boots the application as a public demo: with DONOROS_DEMO_MODE on while
 * the configuration is read and the providers are registered.
 *
 * phpunit.xml sets the variable for the whole run. A variable that is first
 * read from .env is read from it again on every boot, which would replace
 * the value set here.
 *
 * The demo's activity log is written to memory, not to the run's output.
 * `DemoActivityCapture` reads it where a test asks what was written.
 */
trait BootsInDemoMode
{
    private const string VARIABLE = 'DONOROS_DEMO_MODE';

    public function createApplication()
    {
        $app = Environment::during([self::VARIABLE => 'true'], fn () => parent::createApplication());

        $app['config']->set('logging.channels.'.DemoActivityLog::CHANNEL.'.handler_with.stream', 'php://memory');

        return $app;
    }
}
