<?php

namespace App\Actions\Vehicles;

use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;

/**
 * "Véhicules" card of the management dashboard: every van in service with where it stands now,
 * its running or next reservation and its next maintenance.
 */
class DashboardVehicles
{
    private const LIMIT = 12;

    public function __construct(private VehicleBoard $board) {}

    /**
     * @return array{total: int, vehicles: list<array{id: string, plate: string, name: string, thumbnail_url: string|null, status: string, left_out_fitted_items: list<array<string, mixed>>, current_reservation: array<string, mixed>|null, next_reservation: array<string, mixed>|null, next_maintenance: array<string, mixed>|null}>}|null
     */
    public function handle(Station $station, User $viewer): ?array
    {
        if (! $viewer->can('viewAny', Vehicle::class)) {
            return null;
        }

        $vehicles = $station->vehicles()
            ->whereNull('archived_at')
            ->with('equipmentItem.attachments')
            ->get()
            ->sortBy(fn (Vehicle $vehicle): string => mb_strtolower($vehicle->equipmentItem->name.' '.$vehicle->plate))
            ->values();

        if ($vehicles->isEmpty()) {
            return null;
        }

        $shown = $vehicles->take(self::LIMIT);
        $board = $this->board->handle($station, $shown, $viewer);

        return [
            'total' => $vehicles->count(),
            'vehicles' => array_values($shown->map(fn (Vehicle $vehicle): array => [
                'id' => $vehicle->id,
                'plate' => $vehicle->plate,
                'name' => $vehicle->equipmentItem->name,
                'thumbnail_url' => $vehicle->equipmentItem->thumbnail_url ?? $vehicle->equipmentItem->image_url,
                ...$board[$vehicle->id],
            ])->all()),
        ];
    }
}
