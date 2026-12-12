<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Campaign;
use App\Models\Fund;
use App\Models\GivingPage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<GivingPage>
 */
class GivingPageFactory extends Factory
{
    /**
     * Define the model's default state: a published page that lets the
     * donor choose the fund.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = fake()->unique()->city().' Appeal';

        return [
            'title' => $title,
            'slug' => Str::slug($title),
            'preset_amounts' => GivingPage::STANDARD_AMOUNTS,
            'is_published' => true,
        ];
    }

    public function unpublished(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_published' => false,
        ]);
    }

    /**
     * The page that answers at /give.
     */
    public function default(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_default' => true,
            'is_published' => true,
        ]);
    }

    public function forFund(?Fund $fund = null): static
    {
        return $this->state(fn (array $attributes) => [
            'fund_id' => $fund ?? Fund::factory(),
        ]);
    }

    public function forCampaign(?Campaign $campaign = null): static
    {
        return $this->state(fn (array $attributes) => [
            'campaign_id' => $campaign ?? Campaign::factory(),
        ]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'archived_at' => now(),
            'is_default' => false,
        ]);
    }
}
