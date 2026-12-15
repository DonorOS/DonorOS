<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Extensions\ExtensionDiscovery;
use Illuminate\Support\ServiceProvider;

/**
 * Loads the extensions that were installed by placing a directory under
 * `extensions/`. It is the first of the application's providers, so that
 * such an extension is registered where one installed by Composer is:
 * ahead of the workspace's own.
 */
final class ExtensionDiscoveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(ExtensionDiscovery::class)->load($this->app);
    }
}
