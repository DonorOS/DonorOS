<?php

declare(strict_types=1);

namespace DonorOS\MatchingGifts\Database\Factories;

use App\Models\Constituent;
use App\Models\Gift;
use DonorOS\MatchingGifts\Enums\MatchStatus;
use DonorOS\MatchingGifts\Models\GiftMatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftMatch>
 */
final class GiftMatchFactory extends Factory
{
    protected $model = GiftMatch::class;

    /**
     * A match that is expected and has not been sent to the employer.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'gift_id' => Gift::factory()->posted(),
            'employer_id' => Constituent::factory()->organization(),
            'amount_cents' => 10_000,
            'currency' => 'USD',
            'status' => MatchStatus::Expected,
        ];
    }

    public function submitted(string $on = '2026-12-01'): static
    {
        return $this->state(['status' => MatchStatus::Submitted, 'submitted_on' => $on]);
    }

    public function notComing(string $reason = 'The employer ended its program.'): static
    {
        return $this->state(['status' => MatchStatus::NotComing, 'closed_reason' => $reason]);
    }
}
