<?php

declare(strict_types=1);

namespace App\Services\Extensions\Data;

use UnexpectedValueException;

/**
 * What an extension's `composer.json` says of it: where its classes are,
 * which providers load it, and the DonorOS it was built for.
 */
final readonly class ExtensionManifest
{
    /**
     * @param  string  $slug  The name of the extension's directory, which is its slug.
     * @param  array<string, list<string>>  $namespaces  Each namespace, ending in a backslash, with the folders that hold it.
     * @param  list<string>  $providers
     */
    public function __construct(
        public string $slug,
        public string $directory,
        public ?string $package,
        public array $namespaces,
        public array $providers,
        public ?string $requires,
    ) {}

    /**
     * @throws UnexpectedValueException With a reason that is safe to show.
     */
    public static function read(string $directory): self
    {
        $directory = rtrim($directory, '/\\');
        $file = $directory.'/composer.json';

        if (! is_file($file)) {
            throw new UnexpectedValueException('The extension has no composer.json.');
        }

        $manifest = json_decode((string) file_get_contents($file), true);

        if (! is_array($manifest)) {
            throw new UnexpectedValueException('composer.json could not be read as JSON.');
        }

        $namespaces = [];

        foreach ((array) data_get($manifest, 'autoload.psr-4', []) as $namespace => $folders) {
            $folders = array_values(array_filter((array) $folders, is_string(...)));

            if (is_string($namespace) && $namespace !== '' && $folders !== []) {
                $namespaces[rtrim($namespace, '\\').'\\'] = array_map(
                    fn (string $folder): string => rtrim($directory.'/'.trim($folder, '/\\'), '/'),
                    $folders,
                );
            }
        }

        $package = data_get($manifest, 'name');
        $requires = data_get($manifest, 'extra.donoros.requires');

        return new self(
            slug: basename($directory),
            directory: $directory,
            package: is_string($package) && $package !== '' ? $package : null,
            namespaces: $namespaces,
            providers: array_values(array_filter((array) data_get($manifest, 'extra.laravel.providers', []), is_string(...))),
            requires: is_string($requires) && trim($requires) !== '' ? trim($requires) : null,
        );
    }

    /**
     * The manifest of the package a file belongs to: the nearest
     * `composer.json` above it, short of the application's own.
     */
    public static function containing(string $file, string $application): ?self
    {
        $application = rtrim($application, '/\\');
        $directory = dirname($file);

        for ($level = 0; $level < 5 && $directory !== $application && $directory !== dirname($directory); $level++) {
            if (is_file($directory.'/composer.json')) {
                try {
                    return self::read($directory);
                } catch (UnexpectedValueException) {
                    return null;
                }
            }

            $directory = dirname($directory);
        }

        return null;
    }

    /**
     * The file that holds a class, if one of the manifest's namespaces has it.
     */
    public function fileOf(string $class): ?string
    {
        $class = ltrim($class, '\\');

        foreach ($this->namespaces as $namespace => $folders) {
            if (! str_starts_with($class, $namespace)) {
                continue;
            }

            foreach ($folders as $folder) {
                $file = $folder.'/'.str_replace('\\', '/', substr($class, strlen($namespace))).'.php';

                if (is_file($file)) {
                    return $file;
                }
            }
        }

        return null;
    }
}
