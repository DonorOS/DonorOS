<?php

declare(strict_types=1);

namespace App\Services\Mcp\Data;

use App\Enums\McpTier;

/**
 * One tool as the AI Connections reference lists it, with why the person's
 * AI may not use it, if it may not.
 */
final readonly class ToolReference
{
    /**
     * @param  list<array{name: string, description: string, required: bool}>  $arguments
     * @param  string|null  $extension  The name of the extension that adds the tool, for one that is not the core's.
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public McpTier $tier,
        public array $arguments,
        public ?string $refusal,
        public ?string $extension = null,
    ) {}

    public function isAvailable(): bool
    {
        return $this->refusal === null;
    }
}
