<?php

namespace Database\Factories;

use App\Models\EquipmentItem;
use App\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EquipmentItem>
 */
class EquipmentItemFactory extends Factory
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
            'asset_tag' => 'EQ-'.fake()->unique()->numerify('#####'),
            'name' => fake()->randomElement(['Caméra cinéma', 'Zoom', 'Microphone sans fil', 'Panneau LED']),
            'manufacturer' => fake()->randomElement(['Sony', 'Canon', 'Sennheiser', 'Aputure']),
            'model' => strtoupper(fake()->bothify('??-###')),
            'serial_number' => fake()->unique()->bothify('SN-########'),
            'acquired_on' => fake()->dateTimeBetween('-8 years')->format('Y-m-d'),
            'condition' => 'good',
            'lifecycle_status' => 'active',
            'custody_status' => 'available',
        ];
    }

    public function checkedOut(): static
    {
        return $this->state(['custody_status' => 'checked_out']);
    }

    public function pendingInspection(): static
    {
        return $this->state(['custody_status' => 'pending_inspection']);
    }

    public function inMaintenance(): static
    {
        return $this->state(['lifecycle_status' => 'maintenance']);
    }

    /**
     * Declared missing: no known condition and no current location.
     */
    public function missing(): static
    {
        return $this->state([
            'lifecycle_status' => 'missing',
            'condition' => 'missing',
            'current_location_id' => null,
        ]);
    }

    public function retired(): static
    {
        return $this->state(['lifecycle_status' => 'retired', 'retired_at' => now()]);
    }
}
