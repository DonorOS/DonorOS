<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Imports\ImportSource;
use App\Models\ImportRun;
use App\Services\Demo\DemoMode;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

/**
 * The systems DonorOS can read records from, by the key each is registered
 * under.
 *
 * An extension registers a source with `extend()`. The key is the source's
 * `key()`: it is stored with each run, and names where the identifiers of
 * the source's records are kept. This class names no source.
 */
#[Singleton]
final class ImportSourceManager
{
    /**
     * @var array<string, Closure(Container): ImportSource>
     */
    private array $drivers = [];

    public function __construct(
        private readonly Container $container,
        private readonly DemoMode $demo,
    ) {}

    /**
     * Register a source under a key. A key registered again replaces the
     * source that had it.
     *
     * @param  Closure(Container): ImportSource  $driver
     *
     * @throws InvalidArgumentException
     */
    public function extend(string $key, Closure $driver): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) !== 1) {
            throw new InvalidArgumentException(
                "A source's key holds up to 32 lowercase letters, digits, and underscores, and starts with a letter. [{$key}] does not.",
            );
        }

        if ($key === ImportRun::CSV) {
            throw new InvalidArgumentException('[csv] is how an uploaded file is recorded. Register the source under another key.');
        }

        $this->drivers[$key] = $driver;
    }

    /**
     * The keys sources are registered under.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->drivers);
    }

    /**
     * @throws LogicException When a source answers to another key than the one it was registered under.
     */
    public function find(string $key): ?ImportSource
    {
        $driver = $this->drivers[$key] ?? null;

        if ($driver === null) {
            return null;
        }

        $source = $driver($this->container);

        if ($source->key() !== $key) {
            throw new LogicException("The source registered as [{$key}] answers to [{$source->key()}]. Register it under its own key.");
        }

        return $source;
    }

    /**
     * The sources an import can be read from. A public demo offers none: a
     * visitor has no system of their own for it to read.
     *
     * @return list<ImportSource>
     */
    public function available(): array
    {
        if ($this->demo->isEnabled()) {
            return [];
        }

        return array_values(array_filter(array_map($this->find(...), $this->keys())));
    }

    /**
     * The name the identifiers of a source's records are kept under.
     */
    public function referenceSource(ImportSource $source): string
    {
        return ImportMatcher::sourceFor($source->key());
    }

    /**
     * The source whose identifiers are kept under a name, if it names one
     * that is registered.
     */
    public function forReferenceSource(string $referenceSource): ?ImportSource
    {
        foreach ($this->keys() as $key) {
            if (ImportMatcher::sourceFor($key) === $referenceSource) {
                return $this->find($key);
            }
        }

        return null;
    }
}
