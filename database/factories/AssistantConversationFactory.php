<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AssistantArea;
use App\Enums\AssistantStatus;
use App\Models\AssistantConversation;
use App\Models\User;
use App\Services\Assistant\Data\AssistantScreen;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantConversation>
 */
class AssistantConversationFactory extends Factory
{
    /**
     * A conversation opened from Home, with nothing asked yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'session_key' => fake()->unique()->sha256(),
            'status' => AssistantStatus::Ready,
            'areas' => [AssistantArea::Overview->value],
            'screen' => new AssistantScreen(AssistantArea::Overview, 'Home')->toArray(),
            'last_used_at' => now(),
        ];
    }
}
