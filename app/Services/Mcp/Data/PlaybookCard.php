<?php

declare(strict_types=1);

namespace App\Services\Mcp\Data;

use App\Enums\McpTier;

/**
 * One prompt as the AI Connections playbook shows it.
 */
final readonly class PlaybookCard
{
    /**
     * @param  string  $command  The slash command Claude Code runs it with.
     * @param  list<array{name: string, description: string, required: bool}>  $arguments
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public McpTier $tier,
        public string $touches,
        public string $example,
        public string $command,
        public array $arguments,
    ) {}
}
