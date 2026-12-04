<?php

namespace App\Actions\Stations;

use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Make one of the user's stations the active one.
 */
class SwitchStation
{
    public function handle(User $user, Station $station): void
    {
        Gate::forUser($user)->authorize('view', $station);

        $user->update(['current_station_id' => $station->id]);
        $user->setRelation('currentStation', $station);
    }
}
