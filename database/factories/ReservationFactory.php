<?php

namespace Database\Factories;

use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reservation>
 */
class ReservationFactory extends Factory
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
            'requested_by_id' => User::factory(),
            'responsible_user_id' => User::factory(),
            'title' => fake()->sentence(3),
            'purpose' => fake()->sentence(),
            'destination' => fake()->city(),
            'handoff_mode' => 'manager',
            'status' => 'requested',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
        ];
    }

    public function draft(): static
    {
        return $this->state(['status' => 'draft']);
    }

    public function requested(): static
    {
        return $this->state(['status' => 'requested']);
    }

    public function approved(): static
    {
        return $this->state([
            'status' => 'approved',
            'approved_by_id' => User::factory(),
            'approved_at' => now(),
        ]);
    }

    /**
     * An approved loan that started an hour ago and is currently out.
     */
    public function checkedOut(): static
    {
        return $this->approved()->state([
            'status' => 'checked_out',
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addDay(),
            'approved_at' => now()->subDay(),
            'checked_out_at' => now()->subHour(),
        ]);
    }

    /**
     * A loan that went out and came back in the past.
     */
    public function completed(): static
    {
        return $this->approved()->state([
            'status' => 'completed',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDays(2),
            'approved_at' => now()->subDays(4),
            'checked_out_at' => now()->subDays(3),
            'completed_at' => now()->subDays(2),
        ]);
    }
}
