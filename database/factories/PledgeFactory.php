<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PledgeFrequency;
use App\Enums\PledgeStatus;
use App\Models\Constituent;
use App\Models\Pledge;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Pledge>
 */
class PledgeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'constituent_id' => Constituent::factory(),
            'total_cents' => 120_000,
            'currency' => 'USD',
            'frequency' => PledgeFrequency::Monthly,
            'installment_cents' => 10_000,
            'pledged_on' => now()->format('Y-m-d'),
            'starts_on' => now()->format('Y-m-d'),
            'status' => PledgeStatus::Active,
        ];
    }

    public function status(PledgeStatus $status): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => $status,
        ]);
    }
}
