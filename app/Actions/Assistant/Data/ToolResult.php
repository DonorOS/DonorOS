<?php

declare(strict_types=1);

namespace App\Actions\Assistant\Data;

/**
 * What came of running a tool for the assistant.
 */
final readonly class ToolResult
{
    /**
     * @param  string|null  $reviewUrl  Where a person looks at what it saved.
     */
    public function __construct(
        public string $answer,
        public bool $isError = false,
        public ?string $reviewUrl = null,
    ) {}

    public static function error(string $message): self
    {
        return new self($message, isError: true);
    }
}
