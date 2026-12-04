<?php

namespace App\Actions\Vehicles;

use App\Actions\Kits\RestoreKit;
use App\Actions\Ledger\RecordLedgerEntry;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\LedgerEventType;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bring an archived van back into the fleet with its loadout kit.
 *
 * Fitted items that were retired or put in another kit in the meantime stay out of the loadout
 * (RestoreKit only takes back the members that are still free); the vehicle form completes it.
 */
class RestoreVehicle
{
    public function __construct(
        private RestoreKit $restoreKit,
        private RecordLedgerEntry $ledger,
    ) {}

    public function handle(Vehicle $vehicle, User $actor): Vehicle
    {
        return DB::transaction(function () use ($vehicle, $actor): Vehicle {
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicle->id);

            if ($vehicle->archived_at === null) {
                throw ValidationException::withMessages(['vehicle' => 'Ce véhicule n’est pas archivé.']);
            }

            if ($vehicle->equipmentItem->lifecycle_status === EquipmentLifecycleStatus::Retired) {
                throw ValidationException::withMessages([
                    'vehicle' => "Le châssis {$vehicle->equipmentItem->asset_tag} est retiré du service : remettez-le en service avant de restaurer le véhicule.",
                ]);
            }

            $plateHolder = Vehicle::activeWithPlate($vehicle->station_id, $vehicle->plate)
                ->whereKeyNot($vehicle->id)
                ->with('equipmentItem:id,name')
                ->lockForUpdate()
                ->first();

            if ($plateHolder !== null) {
                throw ValidationException::withMessages([
                    'vehicle' => "La plaque {$vehicle->plate} est utilisée par le véhicule actif « {$plateHolder->equipmentItem->name} » ({$plateHolder->plate}) : archivez-le ou changez sa plaque avant de restaurer celui-ci.",
                ]);
            }

            $otherKit = $vehicle->equipmentItem->kits()->where('kits.id', '!=', $vehicle->kit_id)->first();

            if ($otherKit !== null) {
                throw ValidationException::withMessages([
                    'vehicle' => "Le châssis {$vehicle->equipmentItem->asset_tag} fait partie du kit « {$otherKit->name} » : retirez-le de ce kit avant de restaurer le véhicule.",
                ]);
            }

            $before = SaveVehicle::state($vehicle);
            $vehicle->update(['archived_at' => null]);

            if ($vehicle->kit !== null && $vehicle->kit->archived_at !== null) {
                $this->restoreKit->handle($vehicle->kit, $actor);
            }

            $this->ledger->handle(
                $vehicle->station,
                $actor,
                LedgerEventType::VehicleUpdated,
                "Véhicule restauré : {$vehicle->plate}",
                [['equipment_item_id' => $vehicle->equipment_item_id, 'before' => $before, 'after' => SaveVehicle::state($vehicle)]],
                ['kit_id' => $vehicle->kit_id, 'payload' => ['vehicle_id' => $vehicle->id, 'plate' => $vehicle->plate, 'restored' => true]],
            );

            return $vehicle->fresh(['equipmentItem', 'kit.equipmentItems', 'location']) ?? $vehicle;
        });
    }
}
