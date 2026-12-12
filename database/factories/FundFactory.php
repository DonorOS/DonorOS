<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\FundRestriction;
use App\Models\Fund;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Fund>
 */
class FundFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->lastName().' Fund',
            'restriction' => FundRestriction::Unrestricted,
        ];
    }

    public function restricted(): static
    {
        return $this->state(fn (array $attributes) => [
            'restriction' => FundRestriction::Restricted,
        ]);
    }

    /**
     * A fund donors may choose on a giving page.
     */
    public function public(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_public' => true,
        ]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'archived_at' => now(),
        ]);
    }
}
