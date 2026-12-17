<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The records an import source was reading changed while it read them, so
 * that what it handed over may be incomplete: a record was deleted or added
 * on a page already read, and the others moved. What was staged is let go,
 * and the run waits to be read again from the start.
 */
final class ImportSourceChangedException extends RuntimeException
{
    /**
     * @param  string  $message  What the source found, in words that are safe to show.
     */
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
