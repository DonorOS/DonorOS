<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AddressType;
use App\Models\Address;
use App\Models\Constituent;
use App\Models\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Address>
 */
class AddressFactory extends Factory
{
    /**
     * Define the model's default state: an address shared by a household.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'constituent_id' => null,
            'type' => AddressType::Home,
            'line1' => fake()->streetAddress(),
            'city' => fake()->city(),
            'region' => fake()->randomElement(['CA', 'IL', 'NY', 'OR', 'TX']),
            'postal_code' => fake()->postcode(),
            'country' => 'US',
            'is_primary' => false,
        ];
    }

    /**
     * An address that belongs to one constituent instead of a household.
     */
    public function ownedBy(Constituent $constituent): static
    {
        return $this->state(fn (array $attributes) => [
            'household_id' => null,
            'constituent_id' => $constituent->id,
        ]);
    }

    public function primary(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_primary' => true,
        ]);
    }
}
