<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * An extension threw while it was starting or while the workspace asked it
 * for something. The extension is set aside and the core carries on. This
 * is what is reported, with the extension's own exception behind it.
 */
final class ExtensionFailedException extends RuntimeException
{
    public function __construct(
        public readonly string $slug,
        Throwable $previous,
    ) {
        parent::__construct("The extension [{$slug}] was set aside: {$previous->getMessage()}", previous: $previous);
    }

    /**
     * @return array{extension: string}
     */
    public function context(): array
    {
        return ['extension' => $this->slug];
    }
}
