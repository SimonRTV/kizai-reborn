<?php

namespace App\Actions\Stations;

use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Give a station member the baseline team role when they do not hold it yet.
 */
class AssignStationTeamRole
{
    public function __construct(private EnsureStationTeamRole $ensureStationTeamRole) {}

    public function handle(User $user): void
    {
        $role = Role::query()
            ->where('name', (string) config('stations.team_role'))
            ->where('guard_name', 'web')
            ->first() ?? $this->ensureStationTeamRole->handle();

        if (! $user->hasRole($role)) {
            $user->assignRole($role);
        }
    }
}
