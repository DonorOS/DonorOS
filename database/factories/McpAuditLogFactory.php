<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\McpOutcome;
use App\Enums\McpPrimitiveKind;
use App\Enums\McpTier;
use App\Enums\McpTransport;
use App\Models\McpAuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<McpAuditLog>
 */
class McpAuditLogFactory extends Factory
{
    /**
     * A search an AI connection made through Claude.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'client_id' => null,
            'token_id' => null,
            'connection_name' => 'Claude',
            'transport' => McpTransport::Http,
            'kind' => McpPrimitiveKind::Tool,
            'name' => 'search_donors',
            'tier' => McpTier::Read,
            'outcome' => McpOutcome::Succeeded,
            'arguments' => ['query' => '[text, 6 characters]'],
            'message' => null,
            'duration_ms' => 42,
            'created_at' => now(),
        ];
    }
}
