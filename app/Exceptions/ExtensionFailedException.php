<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * An extension threw while it was starting, while the workspace asked it
 * for something, or while it drew what it adds to a page. The core carries
 * on. This is what is reported, with the extension's own exception behind
 * it.
 */
final class ExtensionFailedException extends RuntimeException
{
    /**
     * The extension threw while it started or was asked for something,
     * and has been set aside.
     */
    public function __construct(
        public readonly string $slug,
        Throwable $previous,
        string $what = 'was set aside',
    ) {
        parent::__construct("The extension [{$slug}] {$what}: {$previous->getMessage()}", previous: $previous);
    }

    /**
     * The extension threw while it drew a widget or a section. A notice
     * stands in that part's place, and the extension stays enabled.
     */
    public static function whileDrawing(string $slug, Throwable $previous): self
    {
        return new self($slug, $previous, 'could not draw what it adds to a page');
    }

    /**
     * @return array{extension: string}
     */
    public function context(): array
    {
        return ['extension' => $this->slug];
    }
}
