<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use Tests\Fixtures\Environment;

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
        return Environment::during([self::VARIABLE => ''], fn () => parent::createApplication());
    }
}
