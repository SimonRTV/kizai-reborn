<?php

namespace Database\Factories;

use App\Models\Station;
use App\Models\StationInvitation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StationInvitation>
 */
class StationInvitationFactory extends Factory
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
            'email' => fake()->unique()->safeEmail(),
            'role' => 'member',
            'can_auto_approve' => false,
            'can_self_service' => false,
            'invited_by_id' => User::factory(),
            'expires_at' => now()->addDays(7),
        ];
    }
}
