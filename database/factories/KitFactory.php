<?php

namespace Database\Factories;

use App\Models\Kit;
use App\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Kit>
 */
class KitFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'station_id' => Station::factory(),
            'asset_tag' => 'KIT-'.fake()->unique()->numerify('####'),
            'name' => fake()->randomElement(['Kit caméra ENG', 'Kit audio d’interview', 'Kit d’éclairage']),
            'description' => fake()->sentence(),
        ];
    }

    /**
     * A kit whose members cannot be booked individually (e.g. a vehicle's fitted loadout).
     */
    public function indivisible(): static
    {
        return $this->state(['is_indivisible' => true]);
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }
}
