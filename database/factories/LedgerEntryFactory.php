<?php

namespace Database\Factories;

use App\Models\LedgerEntry;
use App\Models\Station;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Draws each entry's sequence from the station's ledger counter, like RecordLedgerEntry does,
 * so several entries (and later recorded ones) never collide on the per-station sequence.
 *
 * @extends Factory<LedgerEntry>
 */
class LedgerEntryFactory extends Factory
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
            'sequence' => fn (array $attributes): int => $this->nextSequence((int) $attributes['station_id']),
            'event_type' => 'equipment.created',
            'actor_user_id' => User::factory(),
            'actor_name' => fake()->name(),
            'actor_email' => fake()->safeEmail(),
            'summary' => fake()->sentence(),
            'payload' => [],
            'occurred_at' => now(),
        ];
    }

    /**
     * Advance the station's ledger counter and return the new sequence.
     */
    private function nextSequence(int $stationId): int
    {
        return DB::transaction(function () use ($stationId): int {
            $station = Station::query()->lockForUpdate()->findOrFail($stationId);
            $sequence = $station->ledger_sequence + 1;
            $station->update(['ledger_sequence' => $sequence]);

            return $sequence;
        });
    }
}
