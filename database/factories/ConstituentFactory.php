<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ConstituentType;
use App\Enums\HouseholdRole;
use App\Models\Constituent;
use App\Models\Household;
use App\Services\Constituents\ConstituentNameService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Constituent>
 */
class ConstituentFactory extends Factory
{
    /**
     * Define the model's default state: an individual who is the primary
     * member of a household of their own.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $names = new ConstituentNameService;

        return [
            'type' => ConstituentType::Individual,
            'household_id' => Household::factory(),
            'household_role' => HouseholdRole::Primary,
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'organization_name' => null,
            'display_name' => fn (array $attributes): string => $attributes['organization_name']
                ?? $names->displayName($attributes['first_name'], $attributes['last_name'], $attributes['suffix'] ?? null),
            'sort_name' => fn (array $attributes): string => $attributes['organization_name']
                ?? $names->sortName($attributes['first_name'], $attributes['last_name']),
        ];
    }

    /**
     * A company, foundation, or other organization. It has no household.
     */
    public function organization(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ConstituentType::Organization,
            'household_id' => null,
            'household_role' => null,
            'first_name' => null,
            'last_name' => null,
            'organization_name' => fake()->company(),
        ]);
    }

    /**
     * A member of an existing household.
     */
    public function inHousehold(Household $household, HouseholdRole $role = HouseholdRole::Spouse): static
    {
        return $this->state(fn (array $attributes) => [
            'household_id' => $household->id,
            'household_role' => $role,
        ]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'archived_at' => now(),
        ]);
    }

    public function deceased(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_deceased' => true,
        ]);
    }
}
