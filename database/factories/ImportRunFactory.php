<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ImportRunStatus;
use App\Enums\ImportType;
use App\Models\ImportRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportRun>
 */
class ImportRunFactory extends Factory
{
    /**
     * A file of people that has just been uploaded: three columns, matched
     * to the fields their headers name.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => ImportType::Constituents,
            'original_filename' => 'donors.csv',
            'headers' => ['First Name', 'Last Name', 'Email'],
            'mapping' => [0 => 'first_name', 1 => 'last_name', 2 => 'email'],
            'created_by' => User::factory(),
        ];
    }

    /**
     * A file of gifts: who gave, how much, and when.
     */
    public function gifts(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ImportType::Gifts,
            'original_filename' => 'gifts.csv',
            'headers' => ['Email', 'Amount', 'Date'],
            'mapping' => [0 => 'email', 1 => 'amount', 2 => 'gift_date'],
        ]);
    }

    public function status(ImportRunStatus $status): static
    {
        return $this->afterCreating(fn (ImportRun $run) => $run->forceFill(['status' => $status])->save());
    }
}
