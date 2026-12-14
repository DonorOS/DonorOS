<?php

declare(strict_types=1);

namespace App\Actions\Mcp\Data;

use App\Enums\McpOutcome;
use App\Enums\McpPrimitiveKind;
use App\Enums\McpTier;
use App\Models\User;
use App\Services\Mcp\Data\McpConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * One request an AI connection made, and how it ended, for the audit log.
 * The arguments have already been redacted.
 */
final readonly class McpInvocationData
{
    /**
     * @param  array<string, mixed>  $arguments  As `McpArgumentRedactor` leaves them.
     */
    public function __construct(
        public User $user,
        public McpConnection $connection,
        public McpPrimitiveKind $kind,
        public string $name,
        public McpTier $tier,
        public McpOutcome $outcome,
        public array $arguments,
        public int $durationMs,
        public ?string $message = null,
        public ?Model $subject = null,
    ) {}
}
