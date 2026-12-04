<?php

namespace Tests\Concerns;

use App\Actions\Permissions\SyncPolicyPermissions;
use App\Actions\Stations\AssignStationTeamRole;
use App\Actions\Stations\EnsureStationTeamRole;
use App\Enums\MembershipRole;
use App\Models\Station;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Station tenancy helpers for material feature tests.
 *
 * Call setUpStationPermissions() in setUp() before creating station members.
 */
trait InteractsWithStations
{
    protected function setUpStationPermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(SyncPolicyPermissions::class)->handle();
        app(EnsureStationTeamRole::class)->handle();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function createStation(array $attributes = []): Station
    {
        return Station::factory()->create($attributes);
    }

    /**
     * Create a verified user who is a member of the station (current station set, team role assigned).
     *
     * @param  array<string, mixed>  $userAttributes
     */
    protected function createStationMember(
        ?Station $station = null,
        MembershipRole|string $role = 'member',
        bool $canAutoApprove = false,
        bool $canSelfService = false,
        bool $withTeamRole = true,
        array $userAttributes = [],
    ): User {
        $station ??= $this->createStation();
        $user = User::factory()->create($userAttributes);

        $this->attachToStation($user, $station, $role, $canAutoApprove, $canSelfService);
        $user->update(['current_station_id' => $station->id]);
        $user->setRelation('currentStation', $station);

        if ($withTeamRole) {
            app(AssignStationTeamRole::class)->handle($user);
        }

        return $user;
    }

    protected function attachToStation(
        User $user,
        Station $station,
        MembershipRole|string $role = 'member',
        bool $canAutoApprove = false,
        bool $canSelfService = false,
    ): void {
        $station->users()->attach($user, [
            'role' => $role instanceof MembershipRole ? $role->value : $role,
            'can_auto_approve' => $canAutoApprove,
            'can_self_service' => $canSelfService,
        ]);
    }

    /**
     * Replace the user's team role by a copy of it without the given permission.
     */
    protected function revokeMaterialPermission(User $user, string $permission): void
    {
        $teamRole = app(EnsureStationTeamRole::class)->handle();
        $narrowRole = Role::findOrCreate($teamRole->name.' sans '.$permission, 'web');
        $narrowRole->syncPermissions(array_values(array_diff(EnsureStationTeamRole::permissions(), [$permission])));

        $user->removeRole($teamRole);
        $user->assignRole($narrowRole);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }
}
