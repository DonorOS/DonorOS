<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReceiptChannel;
use App\Enums\ReceiptRunRecipientStatus;
use App\Models\ReceiptRun;
use App\Models\ReceiptRunRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReceiptRunRecipient>
 */
class ReceiptRunRecipientFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'receipt_run_id' => ReceiptRun::factory(),
            'position' => fake()->unique()->numberBetween(1, 1_000_000),
            'name' => fake()->name(),
            'channel' => ReceiptChannel::Email,
            'status' => ReceiptRunRecipientStatus::Pending,
        ];
    }
}
