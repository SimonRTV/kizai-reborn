<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\MaintenancePlan;
use App\Models\User;

class MaintenancePlanPolicy
{
    public const VIEW = 'maintenance_plans.view';

    public const MANAGE = 'maintenance_plans.manage';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::MANAGE];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter les plans de maintenance préventive de la station.',
        self::MANAGE => 'Créer, modifier et supprimer les plans de maintenance préventive.',
    ];

    public function viewAny(User $user): bool
    {
        return $user->can(self::VIEW) && $user->currentStation !== null;
    }

    public function view(User $user, MaintenancePlan $maintenancePlan): bool
    {
        return $user->can(self::VIEW) && $user->current_station_id === $maintenancePlan->station_id;
    }

    public function create(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::MANAGE) && $station !== null && $user->canInStation($station, StationCapability::ManageMaintenance);
    }

    public function update(User $user, MaintenancePlan $maintenancePlan): bool
    {
        return $user->can(self::MANAGE)
            && $user->current_station_id === $maintenancePlan->station_id
            && $user->canInStation($maintenancePlan->station, StationCapability::ManageMaintenance);
    }

    public function delete(User $user, MaintenancePlan $maintenancePlan): bool
    {
        return $this->update($user, $maintenancePlan);
    }
}
