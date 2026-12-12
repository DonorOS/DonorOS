<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\DeliveryMethod;
use App\Enums\ReceiptType;
use App\Models\Constituent;
use App\Models\Household;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Receipt>
 */
class ReceiptFactory extends Factory
{
    /**
     * Define the model's default state: a receipt for one gift, sent by email
     * to a constituent. Application code issues receipts with `IssueReceiptAction`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'receipt_number' => fake()->unique()->numberBetween(1, 9_999_999),
            'type' => ReceiptType::SingleGift,
            'constituent_id' => Constituent::factory(),
            'household_id' => null,
            'delivery_method' => DeliveryMethod::Email,
            'currency' => 'USD',
            'total_amount_cents' => 5_000,
            'total_tax_deductible_cents' => 5_000,
            'recipient_name' => fake()->name(),
            'snapshot' => ['lines' => []],
            'body_html' => '<p>Thank you for your gift.</p>',
            'issued_at' => now(),
        ];
    }

    /**
     * An annual statement for a calendar year.
     */
    public function annualStatement(int $year): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ReceiptType::AnnualStatement,
            'period_start' => "{$year}-01-01",
            'period_end' => "{$year}-12-31",
        ]);
    }

    /**
     * Addressed to a household instead of one constituent.
     */
    public function forHousehold(Household $household): static
    {
        return $this->state(fn (array $attributes) => [
            'constituent_id' => null,
            'household_id' => $household->id,
        ]);
    }

    public function voided(): static
    {
        return $this->state(fn (array $attributes) => [
            'voided_at' => now(),
            'void_reason' => 'Issued in error',
        ]);
    }
}
