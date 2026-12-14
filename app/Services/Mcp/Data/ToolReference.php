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
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public McpTier $tier,
        public array $arguments,
        public ?string $refusal,
    ) {}

    public function isAvailable(): bool
    {
        return $this->refusal === null;
    }
}
