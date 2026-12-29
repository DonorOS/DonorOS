<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ConnectionType;
use App\Models\Constituent;
use App\Models\ConstituentConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConstituentConnection>
 */
class ConstituentConnectionFactory extends Factory
{
    /**
     * Define the model's default state: two friends.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'from_constituent_id' => Constituent::factory(),
            'to_constituent_id' => Constituent::factory(),
            'type' => ConnectionType::Friend,
        ];
    }

    public function type(ConnectionType $type): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => $type,
        ]);
    }

    public function between(Constituent $from, Constituent $to): static
    {
        return $this->state(fn (array $attributes) => [
            'from_constituent_id' => $from->id,
            'to_constituent_id' => $to->id,
        ]);
    }
}
