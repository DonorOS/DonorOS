<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Contracts\Extensions\ContributesToAi;
use App\Contracts\Extensions\DonorOSExtension;
use App\Mcp\Servers\DonorOsServer;
use App\Mcp\Tools\ExtensionTool;
use App\Services\Extensions\ExtensionProblems;
use App\Services\Extensions\ExtensionRegistry;
use Illuminate\Container\Attributes\Singleton;
use InvalidArgumentException;
use Throwable;

/**
 * The tools enabled extensions add to AI connections (RFC 002, section 3).
 *
 * A tool is taken only if it extends `ExtensionTool`, which holds it to
 * reading, and is named after its extension, so that it cannot stand in
 * for a tool of the core or of another extension. An extension that
 * offers anything else is reported and set aside.
 */
#[Singleton]
final class ExtensionTools
{
    public function __construct(
        private readonly ExtensionRegistry $registry,
        private readonly ExtensionProblems $problems,
    ) {}

    /**
     * Every tool of every enabled extension, in the order of the
     * extensions' names.
     *
     * @return list<class-string<ExtensionTool>>
     */
    public function classes(): array
    {
        return array_merge(...array_values($this->byExtension()));
    }

    /**
     * The name of the extension each tool belongs to, by the tool's name.
     *
     * @return array<string, string>
     */
    public function owners(): array
    {
        $owners = [];

        foreach ($this->byExtension() as $slug => $classes) {
            foreach ($classes as $class) {
                $owners[app($class)->name()] = $this->registry->find($slug)?->name() ?? $slug;
            }
        }

        return $owners;
    }

    /**
     * @return array<string, list<class-string<ExtensionTool>>>
     */
    public function byExtension(): array
    {
        $added = $this->registry->gather(
            ContributesToAi::class,
            fn (ContributesToAi $extension): array => $extension->aiTools(),
        );

        $core = array_map(fn (string $class): string => app($class)->name(), DonorOsServer::TOOLS);
        $tools = [];

        foreach ($added as $slug => $classes) {
            try {
                $tools[$slug] = array_map(fn (mixed $class): string => self::checked($slug, $class, $core), $classes);
            } catch (Throwable $exception) {
                $this->problems->failed($slug, $exception);
            }
        }

        return $tools;
    }

    /**
     * What is wrong with the AI tools an installed extension offers, turned
     * on or not. For the check.
     *
     * @return list<string>
     */
    public function problemsWith(DonorOSExtension $extension): array
    {
        if (! $extension instanceof ContributesToAi) {
            return [];
        }

        try {
            $core = array_map(fn (string $class): string => app($class)->name(), DonorOsServer::TOOLS);

            foreach ($extension->aiTools() as $class) {
                self::checked($extension->slug(), $class, $core);
            }
        } catch (Throwable $exception) {
            return [$exception instanceof InvalidArgumentException ? $exception->getMessage() : $this->problems->reason($exception)];
        }

        return [];
    }

    /**
     * @param  list<string>  $core  The names of the core's tools.
     * @return class-string<ExtensionTool>
     *
     * @throws InvalidArgumentException
     */
    private static function checked(string $slug, mixed $class, array $core): string
    {
        if (! is_string($class) || ! is_subclass_of($class, ExtensionTool::class)) {
            throw new InvalidArgumentException(
                "The extension [{$slug}] offers an AI tool that does not extend ".ExtensionTool::class.'.',
            );
        }

        $name = app($class)->name();

        if (! str_starts_with($name, $slug.'_') || preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1 || in_array($name, $core, true)) {
            throw new InvalidArgumentException(
                "An extension's AI tool is named by its slug, an underscore, and lowercase letters, digits, and underscores, such as [{$slug}_list]. [{$name}] is not.",
            );
        }

        return $class;
    }
}
