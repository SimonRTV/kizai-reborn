<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\User;
use App\Models\Vehicle;

class VehiclePolicy
{
    public const VIEW = 'vehicles.view';

    public const MANAGE = 'vehicles.manage';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::MANAGE];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter les véhicules de la station.',
        self::MANAGE => 'Créer, modifier et archiver les véhicules et leur dotation fixe.',
    ];

    public function viewAny(User $user): bool
    {
        return $user->can(self::VIEW) && $user->currentStation !== null;
    }

    public function view(User $user, Vehicle $vehicle): bool
    {
        return $user->can(self::VIEW) && $user->current_station_id === $vehicle->station_id;
    }

    public function create(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::MANAGE) && $station !== null && $user->canInStation($station, StationCapability::ManageVehicles);
    }

    /**
     * Archived vehicles are frozen: they can no longer be edited or archived again.
     */
    public function update(User $user, Vehicle $vehicle): bool
    {
        return $vehicle->archived_at === null && $this->manages($user, $vehicle);
    }

    public function archive(User $user, Vehicle $vehicle): bool
    {
        return $this->update($user, $vehicle);
    }

    /**
     * Only an archived vehicle can be restored, by a manager of its station.
     */
    public function restore(User $user, Vehicle $vehicle): bool
    {
        return $vehicle->archived_at !== null && $this->manages($user, $vehicle);
    }

    private function manages(User $user, Vehicle $vehicle): bool
    {
        return $user->can(self::MANAGE)
            && $user->current_station_id === $vehicle->station_id
            && $user->canInStation($vehicle->station, StationCapability::ManageVehicles);
    }
}
