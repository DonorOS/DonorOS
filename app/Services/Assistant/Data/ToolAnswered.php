<?php

declare(strict_types=1);

namespace App\Services\Assistant\Data;

/**
 * What a tool answered a model's call.
 */
final readonly class ToolAnswered
{
    public function __construct(
        public string $callId,
        public string $name,
        public string $content,
        public bool $isError = false,
    ) {}
}
