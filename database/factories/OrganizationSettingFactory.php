<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OrganizationSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrganizationSetting>
 */
class OrganizationSettingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => OrganizationSetting::SINGLETON_ID,
            'name' => fake()->company(),
            'fiscal_year_start_month' => 1,
            'currency' => 'USD',
        ];
    }

    public function fiscalYearStartingIn(int $month): static
    {
        return $this->state(fn (array $attributes) => [
            'fiscal_year_start_month' => $month,
        ]);
    }

    public function withGoal(int $annualGoalCents): static
    {
        return $this->state(fn (array $attributes) => [
            'annual_goal_cents' => $annualGoalCents,
        ]);
    }
}
