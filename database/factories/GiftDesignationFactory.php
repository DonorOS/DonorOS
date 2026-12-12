<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftDesignation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftDesignation>
 */
class GiftDesignationFactory extends Factory
{
    /**
     * Define the model's default state: the whole of a draft gift, to a new fund.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gift_id' => Gift::factory(),
            'fund_id' => Fund::factory(),
            'amount_cents' => fn (array $attributes): int => (int) Gift::query()
                ->whereKey($attributes['gift_id'])
                ->value('amount_cents'),
        ];
    }
}
