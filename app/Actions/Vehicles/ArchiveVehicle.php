<?php

namespace App\Actions\Vehicles;

use App\Actions\Kits\ArchiveKit;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\LedgerEventType;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Take a van out of the fleet: the profile is archived and its loadout kit is archived too, which
 * releases the fitted items. The chassis, the cargo-space location and the history are kept.
 *
 * Refused while the chassis or a fitted item is out, or while reservations still expect them.
 */
class ArchiveVehicle
{
    public function __construct(
        private ArchiveKit $archiveKit,
        private RecordLedgerEntry $ledger,
    ) {}

    public function handle(Vehicle $vehicle, User $actor): Vehicle
    {
        return DB::transaction(function () use ($vehicle, $actor): Vehicle {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);

            if ($vehicle->archived_at !== null) {
                throw ValidationException::withMessages(['vehicle' => 'Ce véhicule est déjà archivé.']);
            }

            $equipmentIds = collect([$vehicle->equipment_item_id])
                ->merge($vehicle->kit?->equipmentItems()->pluck('equipment_items.id') ?? [])
                ->map(fn (mixed $id): string => (string) $id)
                ->unique()
                ->values();
            $out = EquipmentItem::query()
                ->whereIn('id', $equipmentIds)
                ->where('custody_status', '!=', EquipmentCustodyStatus::Available)
                ->orderBy('asset_tag')
                ->pluck('asset_tag');

            if ($out->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'vehicle' => 'Ce véhicule ne peut pas être archivé tant que du matériel est sorti ou attend son inspection : '.$out->implode(', ').'.',
                ]);
            }

            $reservations = $this->blockingReservations($vehicle, $equipmentIds->all());

            if ($reservations !== []) {
                throw ValidationException::withMessages([
                    'vehicle' => 'Ce véhicule est encore attendu par des réservations : '.implode(', ', $reservations).'. Annulez-les ou retirez-en le véhicule avant de l’archiver.',
                ]);
            }

            $before = SaveVehicle::state($vehicle);
            $vehicle->update(['archived_at' => now()]);

            if ($vehicle->kit !== null && $vehicle->kit->archived_at === null) {
                $this->archiveKit->handle($vehicle->kit, $actor);
            }

            $this->ledger->handle(
                $vehicle->station,
                $actor,
                LedgerEventType::VehicleUpdated,
                "Véhicule archivé : {$vehicle->plate}",
                [['equipment_item_id' => $vehicle->equipment_item_id, 'before' => $before, 'after' => SaveVehicle::state($vehicle)]],
                ['kit_id' => $vehicle->kit_id, 'payload' => ['vehicle_id' => $vehicle->id, 'plate' => $vehicle->plate, 'archived' => true]],
            );

            return $vehicle;
        });
    }

    /**
     * Titles (with their start day) of the open reservations that still expect the van or its loadout,
     * or that will travel in it.
     *
     * @param  array<int, string>  $equipmentIds
     * @return list<string>
     */
    private function blockingReservations(Vehicle $vehicle, array $equipmentIds): array
    {
        $timezone = $vehicle->station->timezone;

        return array_values(Reservation::query()
            ->where('station_id', $vehicle->station_id)
            ->whereIn('status', [ReservationStatus::Requested, ReservationStatus::Approved, ReservationStatus::CheckedOut, ReservationStatus::ReturnPending])
            ->where(fn (Builder $query) => $query
                ->where('vehicle_id', $vehicle->id)
                ->orWhereHas('items', fn (Builder $query) => $query
                    ->whereIn('equipment_item_id', $equipmentIds)
                    ->whereIn('status', [ReservationItemStatus::Reserved, ReservationItemStatus::Issued, ReservationItemStatus::ReturnReported])))
            ->where(fn (Builder $query) => $query
                ->where('ends_at', '>', now())
                ->orWhereIn('status', [ReservationStatus::CheckedOut, ReservationStatus::ReturnPending]))
            ->orderBy('starts_at')
            ->limit(10)
            ->get(['id', 'title', 'starts_at'])
            ->map(fn (Reservation $reservation): string => "« {$reservation->title} » ({$reservation->starts_at->setTimezone($timezone)->format('d.m.Y')})")
            ->all());
    }
}
