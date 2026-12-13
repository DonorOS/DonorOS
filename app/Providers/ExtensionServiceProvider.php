<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Extensions\DonorOSExtension;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The service provider an extension extends.
 *
 * It registers the extension with the registry whether or not it is
 * enabled, and loads its migrations, so that enabling it later is a change
 * of configuration and nothing else. Everything the extension does is
 * wired in `registerExtension()` and `bootExtension()`, which run only
 * while it is enabled: a disabled extension adds no route, listener,
 * command, or schedule.
 */
abstract class ExtensionServiceProvider extends ServiceProvider
{
    private ?DonorOSExtension $extension = null;

    /**
     * The extension this provider belongs to.
     */
    abstract protected function makeExtension(): DonorOSExtension;

    /**
     * The folder that holds the extension's migrations, if it has any.
     * Every table they create is named `ext_<slug>_*`.
     */
    protected function migrations(): ?string
    {
        return null;
    }

    /**
     * Bind what the extension needs. Runs only while it is enabled.
     */
    protected function registerExtension(): void {}

    /**
     * Add the extension's routes, listeners, commands, and schedules. Runs
     * only while it is enabled.
     */
    protected function bootExtension(): void {}

    final public function register(): void
    {
        $this->app->make(ExtensionRegistry::class)->register($this->extension());

        if ($this->isEnabled()) {
            $this->registerExtension();
        }
    }

    final public function boot(): void
    {
        $migrations = $this->migrations();

        if ($migrations !== null) {
            $this->loadMigrationsFrom($migrations);
        }

        if ($this->isEnabled()) {
            $this->bootExtension();
        }
    }

    final protected function extension(): DonorOSExtension
    {
        return $this->extension ??= $this->makeExtension();
    }

    final protected function isEnabled(): bool
    {
        return $this->app->make(ExtensionRegistry::class)->isEnabled($this->extension()->slug());
    }
}
