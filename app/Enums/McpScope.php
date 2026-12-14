<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * What a token lets an AI connection do. A scope can only narrow what the
 * person's role allows: it never adds to it.
 */
enum McpScope: string implements HasDescription, HasLabel
{
    /** Read and analyze what the person may see. */
    case Read = 'mcp:read';

    /** Draft records a person then reviews: donors, contact details, notes, and unposted batches. */
    case Write = 'mcp:write';

    public function getLabel(): string
    {
        return match ($this) {
            self::Read => 'Read',
            self::Write => 'Draft',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Read => 'Search and summarize the records you can see.',
            self::Write => 'Add donors, update contact details, log notes, and stage unposted batches for you to review.',
        };
    }

    /**
     * The scopes a connection holds for an access level a person chose.
     *
     * @return list<self>
     */
    public static function forTier(McpTier $tier): array
    {
        return match ($tier) {
            McpTier::Read => [self::Read],
            McpTier::Draft => [self::Read, self::Write],
        };
    }
}
