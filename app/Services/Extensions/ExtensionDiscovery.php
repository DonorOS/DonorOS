<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use App\Providers\ExtensionServiceProvider;
use App\Services\Extensions\Data\ExtensionManifest;
use Composer\InstalledVersions;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Throwable;
use UnexpectedValueException;

/**
 * Finds the extensions that were installed by placing a directory under
 * `extensions/`, and loads each as Composer would have: its namespaces and
 * its providers (RFC 002, section 1).
 *
 * An extension Composer installed is already loaded and is left alone. A
 * directory that cannot be loaded is recorded with the reason, and the
 * rest are still loaded.
 */
final class ExtensionDiscovery
{
    /**
     * Every extension whose classes this process loads, by its directory.
     * One autoloader serves them all, however often the application starts
     * in one process, as it does once for each test.
     *
     * @var array<string, ExtensionManifest>
     */
    private static array $loading = [];

    private static bool $isAutoloading = false;

    public function __construct(
        private readonly Repository $config,
        private readonly ExtensionProblems $problems,
    ) {}

    /**
     * The directories under `extensions/`, each named for a slug.
     *
     * @return list<string>
     */
    public function directories(): array
    {
        $root = rtrim((string) $this->config->get('donoros.extensions.path'), '/\\');

        return $root === '' ? [] : (glob($root.'/*', GLOB_ONLYDIR) ?: []);
    }

    /**
     * Load every extension that has a directory and that Composer has not
     * installed.
     */
    public function load(Application $app): void
    {
        $manifests = [];

        foreach ($this->directories() as $directory) {
            $manifest = $this->manifest($directory);

            if ($manifest !== null) {
                $manifests[] = $manifest;
            }
        }

        if ($manifests === []) {
            return;
        }

        foreach ($manifests as $manifest) {
            self::$loading[$manifest->directory] = $manifest;
        }

        if (! self::$isAutoloading) {
            spl_autoload_register(self::autoload(...));
            self::$isAutoloading = true;
        }

        foreach ($manifests as $manifest) {
            foreach ($manifest->providers as $provider) {
                $this->register($app, $manifest, $provider);
            }
        }
    }

    /**
     * Load a class from the extension whose namespace holds it.
     */
    private static function autoload(string $class): void
    {
        foreach (self::$loading as $manifest) {
            $file = $manifest->fileOf($class);

            if ($file !== null) {
                require_once $file;

                return;
            }
        }
    }

    /**
     * What a directory says of itself, when it is this class's to load.
     */
    private function manifest(string $directory): ?ExtensionManifest
    {
        $slug = basename($directory);

        try {
            $manifest = ExtensionManifest::read($directory);
        } catch (UnexpectedValueException $exception) {
            $this->problems->unloadable($slug, $exception->getMessage());

            return null;
        }

        if ($manifest->package !== null && InstalledVersions::isInstalled($manifest->package)) {
            return null;
        }

        $reason = match (true) {
            preg_match(ExtensionRegistry::SLUG, $slug) !== 1 => 'Its directory is not named for a slug: lowercase letters, digits, and underscores, starting with a letter.',
            $manifest->namespaces === [] => 'Its composer.json maps no namespace under autoload.psr-4.',
            $manifest->providers === [] => 'Its composer.json names no service provider under extra.laravel.providers.',
            default => null,
        };

        if ($reason !== null) {
            $this->problems->unloadable($slug, $reason);

            return null;
        }

        return $manifest;
    }

    private function register(Application $app, ExtensionManifest $manifest, string $provider): void
    {
        try {
            if (! class_exists($provider)) {
                $this->problems->unloadable(
                    $manifest->slug,
                    "Its provider [{$provider}] is in no file under the namespaces its composer.json maps.",
                );

                return;
            }

            if (! is_subclass_of($provider, ExtensionServiceProvider::class)) {
                $this->problems->unloadable(
                    $manifest->slug,
                    "Its provider [{$provider}] does not extend ExtensionServiceProvider, so it was not loaded.",
                );

                return;
            }

            $app->register($provider);
        } catch (Throwable $exception) {
            $this->problems->unloadable($manifest->slug, $exception);
        }
    }
}
