<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ImportRun;
use App\Models\ImportRunRow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportRunRow>
 */
class ImportRunRowFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'import_run_id' => ImportRun::factory(),
            'row_number' => fake()->unique()->numberBetween(2, 100_000),
            'cells' => [fake()->firstName(), fake()->lastName(), fake()->unique()->safeEmail()],
        ];
    }
}
