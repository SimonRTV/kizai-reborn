<?php

namespace App\Http\Requests\Vehicles;

use App\Models\Vehicle;

class UpdateVehicleRequest extends StoreVehicleRequest
{
    /**
     * Vehicles of another station are hidden (404) before the management permission is checked (403).
     */
    public function authorize(): bool
    {
        $vehicle = $this->currentVehicle();
        $user = $this->user();

        abort_unless($vehicle instanceof Vehicle && $user !== null && $vehicle->station_id === $user->current_station_id, 404);

        return $user->can('update', $vehicle);
    }
}
