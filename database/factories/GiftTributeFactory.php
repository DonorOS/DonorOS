<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\TributeType;
use App\Models\Gift;
use App\Models\GiftTribute;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftTribute>
 */
class GiftTributeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gift_id' => Gift::factory(),
            'type' => TributeType::InHonorOf,
            'honoree_name' => fake()->name(),
        ];
    }

    public function inMemory(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => TributeType::InMemoryOf,
        ]);
    }
}
