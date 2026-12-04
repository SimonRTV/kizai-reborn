<?php

namespace Database\Factories;

use App\Models\InventoryAudit;
use App\Models\Location;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InventoryAudit>
 */
class InventoryAuditFactory extends Factory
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
            'location_id' => fn (array $attributes) => Location::factory()->create(['station_id' => $attributes['station_id']])->id,
            'created_by_id' => User::factory(),
            'name' => 'Contrôle '.fake()->word().' '.fake()->word(),
            'status' => 'in_progress',
            'started_at' => now(),
        ];
    }
}
