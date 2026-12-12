<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AffiliationRole;
use App\Models\Affiliation;
use App\Models\Constituent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Affiliation>
 */
class AffiliationFactory extends Factory
{
    /**
     * Define the model's default state: an individual employed by an organization.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'constituent_id' => Constituent::factory(),
            'organization_id' => Constituent::factory()->organization(),
            'role' => AffiliationRole::Employee,
        ];
    }

    public function role(AffiliationRole $role): static
    {
        return $this->state(fn (array $attributes) => [
            'role' => $role,
        ]);
    }
}
