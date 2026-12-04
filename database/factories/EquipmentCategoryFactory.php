<?php

namespace Database\Factories;

use App\Models\EquipmentCategory;
use App\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EquipmentCategory>
 */
class EquipmentCategoryFactory extends Factory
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
            'name' => ucfirst(fake()->unique()->lexify('???? ??????')),
            'color' => '#0B6165',
            'is_active' => true,
        ];
    }
}
