<?php

namespace Database\Factories;

use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReservationItem>
 */
class ReservationItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reservation_id' => Reservation::factory(),
            'equipment_item_id' => EquipmentItem::factory(),
            'status' => 'reserved',
        ];
    }
}
