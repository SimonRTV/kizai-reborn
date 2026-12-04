<?php

namespace Database\Factories;

use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Location;
use App\Models\Station;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Builds a van whose chassis, cargo-space location and loadout all belong to the vehicle's station.
 *
 * @extends Factory<Vehicle>
 */
class VehicleFactory extends Factory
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
            'equipment_item_id' => fn (array $attributes) => EquipmentItem::factory()->state([
                'station_id' => $attributes['station_id'],
                'asset_tag' => 'VAN-'.fake()->unique()->numerify('####'),
                'name' => fake()->randomElement(['Car régie', 'Fourgon ENG', 'Fourgon lumière', 'Véhicule de reportage']),
                'manufacturer' => fake()->randomElement(['Mercedes-Benz', 'Volkswagen', 'Renault', 'Ford']),
                'model' => fake()->randomElement(['Sprinter', 'Crafter', 'Master', 'Transit']),
            ]),
            'kit_id' => null,
            'location_id' => fn (array $attributes) => Location::factory()->state([
                'station_id' => $attributes['station_id'],
                'name' => 'Véhicule '.fake()->unique()->numerify('####'),
                'type' => 'vehicle',
            ]),
            'plate' => 'VD '.fake()->unique()->numerify('### ###'),
            'vin' => strtoupper(fake()->unique()->bothify('WDB##########???')),
            'seats' => 3,
            'payload_kg' => 1200,
            'license_category' => 'B',
            'fuel_type' => 'diesel',
            'odometer_km' => fake()->numberBetween(5_000, 180_000),
        ];
    }

    /**
     * A van without a cargo-space location.
     */
    public function withoutLocation(): static
    {
        return $this->state(['location_id' => null]);
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }

    /**
     * Give the van its permanent fitted loadout: an indivisible kit holding the chassis
     * and the fitted items, all stored in the van's cargo-space location.
     */
    public function withLoadout(int $fittedItems = 3): static
    {
        return $this->afterCreating(function (Vehicle $vehicle) use ($fittedItems): void {
            if ($vehicle->location_id === null) {
                $vehicle->location()->associate(Location::factory()->create([
                    'station_id' => $vehicle->station_id,
                    'name' => 'Véhicule '.$vehicle->plate,
                    'type' => 'vehicle',
                ]));
            }

            $kit = Kit::factory()->indivisible()->create([
                'station_id' => $vehicle->station_id,
                'home_location_id' => $vehicle->location_id,
                'name' => 'Dotation fixe '.$vehicle->plate,
            ]);

            $fitted = EquipmentItem::factory()->count($fittedItems)->create([
                'station_id' => $vehicle->station_id,
                'current_location_id' => $vehicle->location_id,
            ]);

            $kit->equipmentItems()->attach([$vehicle->equipment_item_id, ...$fitted->modelKeys()]);

            $vehicle->kit()->associate($kit);
            $vehicle->save();
        });
    }
}
