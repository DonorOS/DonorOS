<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What a tool, prompt, or resource does with the records: reads them, or
 * drafts something a person reviews. What only people may do has no tier,
 * because no AI connection can reach it.
 */
enum McpTier: string implements HasColor, HasDescription, HasLabel
{
    case Read = 'read';
    case Draft = 'draft';

    public function getLabel(): string
    {
        return match ($this) {
            self::Read => 'Read-only',
            self::Draft => 'Draft-only',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Read => 'Reads and analyzes. Changes nothing.',
            self::Draft => 'Drafts something for a person to review. Never posts, receipts, or charges.',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Read => 'gray',
            self::Draft => 'info',
        };
    }

    /**
     * The scope a token needs for this tier.
     */
    public function scope(): McpScope
    {
        return match ($this) {
            self::Read => McpScope::Read,
            self::Draft => McpScope::Write,
        };
    }
}
