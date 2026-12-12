<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CustomFieldEntity;
use App\Enums\CustomFieldType;
use App\Models\CustomFieldDefinition;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CustomFieldDefinition>
 */
class CustomFieldDefinitionFactory extends Factory
{
    /**
     * Define the model's default state: a text field on constituents.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $label = ucfirst(fake()->unique()->word());

        return [
            'entity' => CustomFieldEntity::Constituent,
            'key' => Str::snake($label),
            'label' => $label,
            'type' => CustomFieldType::Text,
        ];
    }

    /**
     * A field with a fixed list of choices.
     *
     * @param  list<string>  $options
     */
    public function select(array $options): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => CustomFieldType::Select,
            'options' => $options,
        ]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'archived_at' => now(),
        ]);
    }
}
