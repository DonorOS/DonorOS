<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SoftCreditType;
use App\Models\Constituent;
use App\Models\Gift;
use App\Models\SoftCredit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SoftCredit>
 */
class SoftCreditFactory extends Factory
{
    /**
     * Define the model's default state: credit for the whole of a draft gift.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gift_id' => Gift::factory(),
            'constituent_id' => Constituent::factory(),
            'type' => SoftCreditType::Other,
            'amount_cents' => fn (array $attributes): int => (int) Gift::query()
                ->whereKey($attributes['gift_id'])
                ->value('amount_cents'),
        ];
    }

    public function type(SoftCreditType $type): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => $type,
        ]);
    }
}
