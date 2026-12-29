<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AssistantArea;
use App\Models\AssistantUsage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantUsage>
 */
class AssistantUsageFactory extends Factory
{
    /**
     * A question from Home that cost a cent.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'anthropic',
            'model' => 'claude-opus-5-6',
            'area' => AssistantArea::Overview,
            'input_tokens' => 2_000,
            'output_tokens' => 100,
            'cache_read_tokens' => 0,
            'cache_write_tokens' => 0,
            'cost_micros' => 10_000,
            'created_at' => now(),
        ];
    }
}
