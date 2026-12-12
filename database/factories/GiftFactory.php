<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\GiftEntryType;
use App\Enums\GiftStatus;
use App\Enums\PaymentMethod;
use App\Models\Campaign;
use App\Models\Constituent;
use App\Models\Fund;
use App\Models\Gift;
use App\Models\GiftDesignation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Gift>
 */
class GiftFactory extends Factory
{
    /**
     * Define the model's default state: a draft cash gift with no
     * designations. Application code records gifts with `RecordGiftAction`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'entry_type' => GiftEntryType::Gift,
            'status' => GiftStatus::Draft,
            'donor_id' => Constituent::factory(),
            'gift_date' => fake()->dateTimeBetween('-1 year')->format('Y-m-d'),
            'amount_cents' => fake()->numberBetween(1_000, 100_000),
            'currency' => 'USD',
            'fair_market_value_cents' => 0,
            'tax_deductible_cents' => fn (array $attributes): int => $attributes['amount_cents'] - $attributes['fair_market_value_cents'],
            'payment_method' => PaymentMethod::Check,
        ];
    }

    /**
     * Designate the whole gift to one fund.
     */
    public function designatedTo(Fund $fund, ?Campaign $campaign = null): static
    {
        return $this->afterCreating(function (Gift $gift) use ($fund, $campaign): void {
            GiftDesignation::factory()->create([
                'gift_id' => $gift->id,
                'fund_id' => $fund->id,
                'campaign_id' => $campaign?->id,
                'amount_cents' => $gift->amount_cents,
            ]);
        });
    }

    /**
     * Post the gift after it is created, as the database requires. A gift
     * with no designations is designated in full to a new fund first. Apply
     * this state after any that add designations.
     */
    public function posted(): static
    {
        return $this->afterCreating(function (Gift $gift): void {
            if ($gift->designations()->doesntExist()) {
                GiftDesignation::factory()->create([
                    'gift_id' => $gift->id,
                    'amount_cents' => $gift->amount_cents,
                ]);
            }

            $gift->forceFill(['status' => GiftStatus::Posted, 'posted_at' => now()])->save();
        });
    }
}
