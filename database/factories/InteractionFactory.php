<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\InteractionType;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\Household;
use App\Models\Interaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Interaction>
 */
class InteractionFactory extends Factory
{
    /**
     * Define the model's default state: a note about a constituent.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => InteractionType::Note,
            'constituent_id' => Constituent::factory(),
            'household_id' => null,
            'gift_id' => null,
            'subject' => fake()->sentence(4),
            'body' => fake()->paragraph(),
            'occurred_at' => now(),
        ];
    }

    public function aboutHousehold(Household $household): static
    {
        return $this->state(fn (array $attributes) => [
            'constituent_id' => null,
            'household_id' => $household->id,
            'gift_id' => null,
        ]);
    }

    public function aboutGift(Gift $gift): static
    {
        return $this->state(fn (array $attributes) => [
            'constituent_id' => null,
            'household_id' => null,
            'gift_id' => $gift->id,
        ]);
    }

    /**
     * An open task with a due date.
     */
    public function task(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => InteractionType::Task,
            'occurred_at' => null,
            'due_on' => now()->addWeek()->format('Y-m-d'),
        ]);
    }
}
