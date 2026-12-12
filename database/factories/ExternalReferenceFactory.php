<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Constituent;
use App\Models\ExternalReference;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExternalReference>
 */
class ExternalReferenceFactory extends Factory
{
    /**
     * Define the model's default state: a constituent's identifier in a
     * previous donor database.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'referenceable_type' => 'constituent',
            'referenceable_id' => Constituent::factory(),
            'source' => 'legacy_import',
            'external_id' => (string) fake()->unique()->numberBetween(1, 9_999_999),
        ];
    }
}
