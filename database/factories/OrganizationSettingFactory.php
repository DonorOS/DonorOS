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
            'match_keys_built_at' => now(),
        ];
    }

    /**
     * As an installation is before the keys of the constituents it already
     * had are built.
     */
    public function withoutMatchKeys(): static
    {
        return $this->state(fn (array $attributes) => [
            'match_keys_built_at' => null,
        ]);
    }

    /**
     * With the legal name and EIN a receipt needs, and a mailing address.
     */
    public function readyForReceipts(): static
    {
        return $this->state(fn (array $attributes) => [
            'legal_name' => 'Riverbend Community Fund, Inc.',
            'ein' => '123456789',
            'address_line1' => '200 Mill Street',
            'city' => 'Riverbend',
            'region' => 'OH',
            'postal_code' => '45202',
            'country' => 'US',
            'contact_email' => 'giving@riverbend.example',
            'contact_phone' => '(513) 555-0100',
            'signer_name' => 'Jordan Ellis',
            'signer_title' => 'Executive Director',
        ]);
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
