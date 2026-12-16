<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * An import source could not be read just now: it could not be reached, it
 * was asked too often, or it is not connected. The run stays where it
 * stands and can be carried on.
 */
final class ImportSourceUnavailableException extends RuntimeException
{
    /**
     * @param  string  $message  Why, in words that are safe to show.
     * @param  int|null  $retryAfterSeconds  How long the other system said to wait, when it said.
     */
    public function __construct(
        string $message,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
