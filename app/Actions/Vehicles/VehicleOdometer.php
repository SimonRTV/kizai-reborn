<?php

namespace App\Actions\Vehicles;

use App\Models\EquipmentItem;
use App\Models\Vehicle;
use Illuminate\Validation\ValidationException;

/**
 * Optional odometer readings taken on the chassis line of a van at handover and at return.
 *
 * A reading is never required. It is only kept for the chassis of a vehicle (ignored on any other line),
 * it can never be lower than the last known reading of the van, and an accepted reading becomes the
 * van's current odometer.
 */
class VehicleOdometer
{
    /**
     * The validated reading for a reservation line, or null when there is none or the item is not a chassis.
     *
     * @throws ValidationException when the reading is lower than the van's last known odometer
     */
    public function reading(EquipmentItem $equipment, ?int $odometerKm, string $errorKey): ?int
    {
        if ($odometerKm === null) {
            return null;
        }

        $vehicle = $this->vehicleOf($equipment);

        if ($vehicle === null) {
            return null;
        }

        if ($odometerKm < $vehicle->odometer_km) {
            $last = number_format($vehicle->odometer_km, 0, ',', ' ');

            throw ValidationException::withMessages([
                $errorKey => "Le kilométrage doit être supérieur ou égal au dernier relevé du véhicule {$vehicle->plate} ({$last} km).",
            ]);
        }

        return $odometerKm;
    }

    /**
     * Make an accepted reading the current odometer of the van (a reading never moves it back).
     */
    public function record(EquipmentItem $equipment, ?int $odometerKm): void
    {
        if ($odometerKm === null) {
            return;
        }

        $vehicle = $this->vehicleOf($equipment);

        if ($vehicle !== null && $odometerKm > $vehicle->odometer_km) {
            $vehicle->update(['odometer_km' => $odometerKm]);
        }
    }

    private function vehicleOf(EquipmentItem $equipment): ?Vehicle
    {
        return Vehicle::query()->where('equipment_item_id', $equipment->id)->lockForUpdate()->first();
    }
}
