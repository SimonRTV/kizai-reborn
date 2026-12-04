<?php

namespace App\Policies;

use App\Models\Location;
use App\Models\User;

class LocationPolicy
{
    public const MANAGE = 'locations.manage';

    /** @var list<string> */
    public const PERMISSIONS = [self::MANAGE];

    /** @var array<string, string> */
    public const PERMISSION_DESCRIPTIONS = [
        self::MANAGE => 'Créer et modifier les emplacements de la station.',
    ];

    public function viewAny(User $user): bool
    {
        return $user->currentStation !== null;
    }

    public function view(User $user, Location $location): bool
    {
        return $user->current_station_id === $location->station_id;
    }

    public function create(User $user): bool
    {
        $station = $user->currentStation;

        return $user->can(self::MANAGE) && $station !== null && $user->managesStation($station);
    }

    public function update(User $user, Location $location): bool
    {
        return $user->can(self::MANAGE) && $this->view($user, $location) && $user->managesStation($location->station);
    }
}
