<?php

declare(strict_types=1);

namespace Tests\Fixtures\Extensions;

use App\Contracts\Extensions\DonorOSExtension;
use App\Providers\ExtensionServiceProvider;

/**
 * The service provider of the sample extension. It leaves a mark for each
 * stage it was allowed to run.
 */
final class SampleExtensionServiceProvider extends ExtensionServiceProvider
{
    protected function makeExtension(): DonorOSExtension
    {
        return new SampleExtension;
    }

    protected function registerExtension(): void
    {
        $this->app->instance('sample-extension.registered', true);
    }

    protected function bootExtension(): void
    {
        $this->app->instance('sample-extension.booted', true);
    }
}
