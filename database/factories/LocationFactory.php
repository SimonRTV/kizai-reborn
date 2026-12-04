<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Location>
 */
class LocationFactory extends Factory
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
            'name' => fake()->unique()->streetName().' equipment room',
            'type' => 'storage',
            'address' => fake()->optional()->address(),
            'is_active' => true,
        ];
    }
}
