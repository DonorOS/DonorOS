<?php

declare(strict_types=1);

namespace App\Services\Mcp\Data;

use App\Enums\McpTier;
use Carbon\CarbonImmutable;

/**
 * A connection a person has: an AI app they approved, or a personal access
 * token they made.
 */
final readonly class AiConnection
{
    /**
     * @param  'app'|'token'  $kind
     * @param  string  $key  The client's id for an app, the token's id for a token.
     */
    public function __construct(
        public string $kind,
        public string $key,
        public string $name,
        public McpTier $tier,
        public CarbonImmutable $since,
        public ?CarbonImmutable $expiresAt,
        public ?CarbonImmutable $lastUsedAt,
    ) {}

    public function isApp(): bool
    {
        return $this->kind === 'app';
    }
}
