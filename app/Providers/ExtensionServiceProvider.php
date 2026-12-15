<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Extensions\DonorOSExtension;
use App\Services\Extensions\Data\ExtensionManifest;
use App\Services\Extensions\ExtensionCompatibility;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use Throwable;

/**
 * The service provider an extension extends.
 *
 * It registers the extension with the registry whether or not it is
 * enabled, and loads its migrations, so that enabling it later is a change
 * of configuration and nothing else. Everything the extension does is
 * wired in `registerExtension()` and `bootExtension()`, which run only
 * while it is enabled: a disabled extension adds no route, listener,
 * command, or schedule.
 *
 * An extension that throws here is reported and set aside, and the core
 * carries on. Its migrations are still loaded, so that a table it was
 * waiting for is there the next time it starts. Nothing of an extension
 * built for another DonorOS is run, its migrations included.
 */
abstract class ExtensionServiceProvider extends ServiceProvider
{
    private ?DonorOSExtension $extension = null;

    /**
     * Whether the extension was registered and may be started.
     */
    private bool $usable = false;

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
        $problems = $this->app->make(ExtensionProblems::class);

        try {
            $slug = $this->extension()->slug();
            $this->app->make(ExtensionRegistry::class)->register($this->extension());
        } catch (Throwable $exception) {
            $problems->unloadable(static::class, $exception);

            return;
        }

        $refusal = $this->app->make(ExtensionCompatibility::class)->refusal($this->requiredVersion());

        if ($refusal !== null) {
            $problems->incompatible($slug, $refusal);

            return;
        }

        $this->usable = true;

        if ($this->isEnabled()) {
            $problems->attempt($slug, fn () => $this->registerExtension());
        }
    }

    final public function boot(): void
    {
        if (! $this->usable) {
            return;
        }

        $problems = $this->app->make(ExtensionProblems::class);
        $slug = $this->extension()->slug();

        $problems->attempt($slug, function (): void {
            $migrations = $this->migrations();

            if ($migrations !== null) {
                $this->loadMigrationsFrom($migrations);
            }
        });

        if ($this->isEnabled()) {
            $problems->attempt($slug, fn () => $this->bootExtension());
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

    /**
     * The DonorOS the extension's package says it was built for, if it says.
     */
    private function requiredVersion(): ?string
    {
        $file = (new ReflectionClass(static::class))->getFileName();

        return $file === false ? null : ExtensionManifest::containing($file, $this->app->basePath())?->requires;
    }
}
