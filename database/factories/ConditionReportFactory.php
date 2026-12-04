<?php

namespace Database\Factories;

use App\Models\ConditionReport;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConditionReport>
 */
class ConditionReportFactory extends Factory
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
            'reservation_id' => Reservation::factory(),
            'reservation_item_id' => ReservationItem::factory(),
            'equipment_item_id' => EquipmentItem::factory(),
            'actor_user_id' => User::factory(),
            'phase' => 'checkout',
            'condition' => 'good',
            'notes' => fake()->sentence(),
            'reported_at' => now(),
        ];
    }
}
