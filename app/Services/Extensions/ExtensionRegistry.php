<?php

declare(strict_types=1);

namespace App\Services\Extensions;

use App\Contracts\Extensions\DeclaresKind;
use App\Contracts\Extensions\DonorOSExtension;
use App\Enums\ExtensionKind;
use Closure;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The extensions installed with the application, and which of them are
 * enabled.
 *
 * An extension's service provider registers it here whether or not it is
 * enabled. Enabling is the operator's choice, made in the environment with
 * `DONOROS_ENABLED_EXTENSIONS`: an extension cannot enable itself. One that
 * threw, or was built for another DonorOS, is set aside and is not enabled
 * whatever the environment says.
 */
#[Singleton]
final class ExtensionRegistry
{
    /**
     * What a slug may be: lowercase letters, digits, and underscores,
     * starting with a letter. It names the extension's directory, its
     * tables, and its settings pages.
     */
    public const string SLUG = '/^[a-z][a-z0-9_]*$/';

    /**
     * @var array<string, DonorOSExtension>
     */
    private array $extensions = [];

    public function __construct(
        private readonly Repository $config,
        private readonly ExtensionProblems $problems = new ExtensionProblems,
    ) {}

    /**
     * @throws InvalidArgumentException
     * @throws LogicException
     */
    public function register(DonorOSExtension $extension): void
    {
        $slug = $extension->slug();

        if (preg_match(self::SLUG, $slug) !== 1) {
            throw new InvalidArgumentException(
                "An extension's slug holds lowercase letters, digits, and underscores, and starts with a letter. [{$slug}] does not.",
            );
        }

        $registered = $this->extensions[$slug] ?? null;

        if ($registered !== null && $registered::class !== $extension::class) {
            throw new LogicException('Two extensions are named ['.$slug.']: '.$registered::class.' and '.$extension::class.'.');
        }

        $this->extensions[$slug] = $extension;
    }

    /**
     * Every installed extension, by name.
     *
     * @return list<DonorOSExtension>
     */
    public function all(): array
    {
        $extensions = array_values($this->extensions);

        usort($extensions, fn (DonorOSExtension $a, DonorOSExtension $b): int => strcasecmp($a->name(), $b->name()));

        return $extensions;
    }

    /**
     * The installed extensions that say they are of a kind, enabled or not,
     * by name.
     *
     * @return list<DonorOSExtension&DeclaresKind>
     */
    public function ofKind(ExtensionKind $kind): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (DonorOSExtension $extension): bool => $extension instanceof DeclaresKind && $extension->kind() === $kind,
        ));
    }

    public function find(string $slug): ?DonorOSExtension
    {
        return $this->extensions[$slug] ?? null;
    }

    public function isEnabled(string $slug): bool
    {
        return isset($this->extensions[$slug])
            && in_array($slug, $this->enabledSlugs(), true)
            && ! $this->problems->hasSetAside($slug);
    }

    /**
     * The installed extensions that are enabled, by name.
     *
     * @return list<DonorOSExtension>
     */
    public function enabled(): array
    {
        return array_values(array_filter(
            $this->all(),
            fn (DonorOSExtension $extension): bool => $this->isEnabled($extension->slug()),
        ));
    }

    /**
     * The enabled extensions that take part in a hook.
     *
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return list<T>
     */
    public function implementing(string $contract): array
    {
        $implementing = [];

        foreach ($this->enabled() as $extension) {
            if ($extension instanceof $contract) {
                $implementing[] = $extension;
            }
        }

        return $implementing;
    }

    /**
     * What each enabled extension that takes part in a hook answers, by
     * slug. One that throws is reported and set aside, and the rest are
     * still asked.
     *
     * @template T of object
     * @template TAnswer
     *
     * @param  class-string<T>  $contract
     * @param  Closure(T): TAnswer  $ask
     * @return array<string, TAnswer>
     */
    public function gather(string $contract, Closure $ask): array
    {
        $answers = [];

        foreach ($this->enabled() as $extension) {
            if (! $extension instanceof $contract) {
                continue;
            }

            try {
                $answers[$extension->slug()] = $ask($extension);
            } catch (Throwable $exception) {
                $this->problems->failed($extension->slug(), $exception);
            }
        }

        return $answers;
    }

    /**
     * Slugs that are enabled in configuration and name nothing installed.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return array_values(array_filter(
            $this->enabledSlugs(),
            fn (string $slug): bool => ! isset($this->extensions[$slug]),
        ));
    }

    /**
     * @return list<string>
     */
    private function enabledSlugs(): array
    {
        $slugs = [];

        foreach ((array) $this->config->get('donoros.extensions.enabled', []) as $slug) {
            if (is_string($slug) && $slug !== '' && ! in_array($slug, $slugs, true)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }
}
