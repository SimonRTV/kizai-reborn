<?php

namespace Database\Factories;

use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EquipmentIssue>
 */
class EquipmentIssueFactory extends Factory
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
            'equipment_item_id' => EquipmentItem::factory(),
            'opened_by_id' => User::factory(),
            'type' => 'maintenance',
            'status' => 'open',
            'description' => fake()->sentence(),
            'opened_at' => now(),
        ];
    }
}
