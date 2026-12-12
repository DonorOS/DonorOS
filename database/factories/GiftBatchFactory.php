<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\GiftBatchStatus;
use App\Models\GiftBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftBatch>
 */
class GiftBatchFactory extends Factory
{
    /**
     * Define the model's default state: an open batch with no tally.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Mail batch '.fake()->unique()->numberBetween(1, 99_999),
            'currency' => 'USD',
            'status' => GiftBatchStatus::Open,
        ];
    }

    /**
     * The count and total on the tally sheet.
     */
    public function expecting(int $count, int $totalCents): static
    {
        return $this->state(fn (array $attributes) => [
            'expected_count' => $count,
            'expected_total_cents' => $totalCents,
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GiftBatchStatus::Closed,
            'closed_at' => now(),
        ]);
    }

    public function posted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => GiftBatchStatus::Posted,
            'posted_at' => now(),
        ]);
    }
}
