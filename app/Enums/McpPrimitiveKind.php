<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The three things an MCP server offers: tools a model calls, prompts a
 * person starts, and resources a client reads.
 */
enum McpPrimitiveKind: string implements HasLabel
{
    case Tool = 'tool';
    case Prompt = 'prompt';
    case Resource = 'resource';

    public function getLabel(): string
    {
        return match ($this) {
            self::Tool => 'Tool',
            self::Prompt => 'Prompt',
            self::Resource => 'Resource',
        };
    }
}
