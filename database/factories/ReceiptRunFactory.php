<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ReceiptRunStatus;
use App\Enums\ReceiptRunType;
use App\Models\GiftBatch;
use App\Models\ReceiptRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReceiptRun>
 */
class ReceiptRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => ReceiptRunType::Unacknowledged,
            'status' => ReceiptRunStatus::Queued,
        ];
    }

    public function forBatch(GiftBatch $batch): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ReceiptRunType::Batch,
            'gift_batch_id' => $batch->id,
        ]);
    }

    public function forYear(int $year): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => ReceiptRunType::AnnualStatements,
            'tax_year' => $year,
        ]);
    }

    public function finished(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ReceiptRunStatus::Finished,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
    }
}
