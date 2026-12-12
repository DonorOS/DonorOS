<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Household>
 */
class HouseholdFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $firstName = fake()->firstName();
        $lastName = fake()->lastName();

        return [
            'name' => "{$lastName} Household",
            'formal_salutation' => "{$firstName} {$lastName}",
            'informal_salutation' => $firstName,
        ];
    }

    /**
     * Names written by hand, which are not regenerated from the members.
     */
    public function customNaming(): static
    {
        return $this->state(fn (array $attributes) => [
            'has_custom_naming' => true,
        ]);
    }
}
