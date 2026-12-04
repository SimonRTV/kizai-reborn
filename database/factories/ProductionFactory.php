<?php

namespace Database\Factories;

use App\Models\Production;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Production>
 */
class ProductionFactory extends Factory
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
            'created_by_id' => User::factory(),
            'lead_user_id' => null,
            'code' => 'PROD-'.fake()->unique()->numerify('####'),
            'name' => fake()->randomElement(['Journal du soir', 'Émission matinale', 'Sport régional', 'Documentaire', 'Débat politique']),
            'client' => fake()->optional()->company(),
            'status' => 'planned',
            'starts_on' => now()->addDays(3)->toDateString(),
            'ends_on' => now()->addDays(5)->toDateString(),
            'location_name' => fake()->city(),
            'location_address' => fake()->optional()->streetAddress(),
        ];
    }

    public function confirmed(): static
    {
        return $this->state(['status' => 'confirmed']);
    }

    /**
     * A finished shoot whose dates are in the past.
     */
    public function wrapped(): static
    {
        return $this->state([
            'status' => 'wrapped',
            'starts_on' => now()->subDays(5)->toDateString(),
            'ends_on' => now()->subDays(3)->toDateString(),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => 'cancelled']);
    }

    public function archived(): static
    {
        return $this->state(['archived_at' => now()]);
    }

    /**
     * Set the lead user (an existing user, or a new one when omitted).
     */
    public function ledBy(?User $user = null): static
    {
        return $this->state(['lead_user_id' => $user ?? User::factory()]);
    }
}
