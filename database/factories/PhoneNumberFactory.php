<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PhoneType;
use App\Models\Constituent;
use App\Models\PhoneNumber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PhoneNumber>
 */
class PhoneNumberFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'constituent_id' => Constituent::factory(),
            'number' => fake()->unique()->e164PhoneNumber(),
            'type' => PhoneType::Mobile,
            'is_primary' => false,
        ];
    }

    public function primary(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_primary' => true,
        ]);
    }
}
