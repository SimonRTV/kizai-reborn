<?php

namespace App\Actions\Reservations;

use App\Models\Kit;
use App\Models\Station;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;

/**
 * Equipment that belongs to an indivisible kit (the fitted loadout of a van, a flight-cased kit) can only
 * be booked, carted and checked out through its kit: this tells which kit (and van) holds each item.
 */
class IndivisibleKitMembership
{
    /**
     * @param  array<int, string>  $equipmentIds
     * @return array<string, array{kit_id: string, kit_asset_tag: string, kit_name: string, vehicle_id: string|null, vehicle_plate: string|null}>
     */
    public function forEquipment(Station $station, array $equipmentIds): array
    {
        if ($equipmentIds === []) {
            return [];
        }

        $kits = Kit::query()
            ->where('station_id', $station->id)
            ->where('is_indivisible', true)
            ->whereNull('archived_at')
            ->whereHas('equipmentItems', fn (Builder $query) => $query->whereIn('equipment_items.id', $equipmentIds))
            ->with([
                'equipmentItems' => fn ($query) => $query->whereIn('equipment_items.id', $equipmentIds)->select('equipment_items.id'),
                'vehicle' => fn ($query) => $query->whereNull('archived_at')->select(['id', 'kit_id', 'plate']),
            ])
            ->get(['id', 'asset_tag', 'name']);
        $memberships = [];

        foreach ($kits as $kit) {
            foreach ($kit->equipmentItems as $item) {
                $memberships[(string) $item->id] = [
                    'kit_id' => $kit->id,
                    'kit_asset_tag' => $kit->asset_tag,
                    'kit_name' => $kit->name,
                    'vehicle_id' => $kit->vehicle?->id,
                    'vehicle_plate' => $kit->vehicle?->plate,
                ];
            }
        }

        return $memberships;
    }

    /**
     * The chassis of archived vans among the given equipment, with their plate: a van taken out of the fleet
     * cannot be booked or checked out, not even through its chassis alone, until it is restored.
     *
     * @param  array<int, string>  $equipmentIds
     * @return array<string, string> Plate keyed by chassis equipment id
     */
    public function archivedVehicleChassis(Station $station, array $equipmentIds): array
    {
        if ($equipmentIds === []) {
            return [];
        }

        return Vehicle::query()
            ->where('station_id', $station->id)
            ->whereNotNull('archived_at')
            ->whereIn('equipment_item_id', $equipmentIds)
            ->pluck('plate', 'equipment_item_id')
            ->mapWithKeys(fn (mixed $plate, mixed $equipmentId): array => [(string) $equipmentId => (string) $plate])
            ->all();
    }

    /**
     * French explanation pointing to the van or the kit to book instead (with a final period).
     *
     * @param  array{kit_id: string, kit_asset_tag: string, kit_name: string, vehicle_id: string|null, vehicle_plate: string|null}  $membership
     */
    public function reason(array $membership): string
    {
        return $membership['vehicle_plate'] !== null
            ? "Fait partie de la dotation du véhicule {$membership['vehicle_plate']} — réservez le véhicule."
            : "Fait partie du kit indivisible « {$membership['kit_name']} » — réservez le kit complet.";
    }
}
