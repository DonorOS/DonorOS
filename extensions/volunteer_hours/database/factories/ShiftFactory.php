<?php

declare(strict_types=1);

namespace DonorOS\VolunteerHours\Database\Factories;

use App\Models\Constituent;
use DonorOS\VolunteerHours\Models\Shift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
final class ShiftFactory extends Factory
{
    protected $model = Shift::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'constituent_id' => Constituent::factory(),
            'worked_on' => '2026-12-01',
            'minutes' => 120,
            'activity' => 'Packing boxes',
        ];
    }
}
