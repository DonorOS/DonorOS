<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ImportMigration;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportMigration>
 */
class ImportMigrationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // One migration from a source is open at a time, so each takes a source of its own.
            'source' => fake()->unique()->lexify('source_??????'),
            'options' => ['types' => ['constituents', 'gifts'], 'mark_acknowledged' => true],
            'created_by' => User::factory(),
        ];
    }
}
