<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AssistantMessageKind;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantMessage>
 */
class AssistantMessageFactory extends Factory
{
    /**
     * A question a person asked.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversation_id' => AssistantConversation::factory(),
            'turn' => 1,
            'kind' => AssistantMessageKind::Question,
            'content' => ['text' => 'How is giving this year?', 'context' => 'The person is on the screen "Home".'],
        ];
    }
}
