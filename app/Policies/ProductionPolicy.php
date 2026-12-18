<?php

namespace App\Policies;

use App\Enums\StationCapability;
use App\Models\Production;
use App\Models\User;

class ProductionPolicy
{
    public const VIEW = 'productions.view';

    public const MANAGE = 'productions.manage';

    /** @var list<string> */
    public const PERMISSIONS = [self::VIEW, self::MANAGE];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::VIEW => 'Consulter les productions de la station.',
        self::MANAGE => 'Créer des productions, puis modifier et archiver celles que l’on a créées ou que l’on dirige (toutes celles de la station pour ses responsables).',
    ];

    public function viewAny(User $user): bool
    {
        return $user->can(self::VIEW) && $user->currentStation !== null;
    }

    public function view(User $user, Production $production): bool
    {
        return $user->can(self::VIEW) && $user->current_station_id === $production->station_id;
    }

    /**
     * Any member of the active station may open a production.
     */
    public function create(User $user): bool
    {
        return $user->can(self::MANAGE) && $user->currentStation !== null;
    }

    /**
     * Station managers, the creator and the lead user may edit a production.
     */
    public function update(User $user, Production $production): bool
    {
        return $user->can(self::MANAGE)
            && $user->current_station_id === $production->station_id
            && ($user->canInStation($production->station, StationCapability::ManageProductions)
                || $production->created_by_id === $user->id
                || $production->lead_user_id === $user->id);
    }

    public function archive(User $user, Production $production): bool
    {
        return $this->update($user, $production);
    }

    public function restore(User $user, Production $production): bool
    {
        return $this->update($user, $production);
    }
}
