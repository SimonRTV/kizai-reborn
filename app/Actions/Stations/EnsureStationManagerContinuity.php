<?php

namespace App\Actions\Stations;

use App\Enums\MembershipRole;
use App\Models\Station;
use App\Models\User;

/**
 * Keep shared stations repairable: a station with other members must keep an active manager.
 *
 * Call inside a transaction; the user's managed stations are locked while they are inspected.
 */
class EnsureStationManagerContinuity
{
    /**
     * The first non-archived station (by name) that has other members and no active manager besides the given user.
     */
    public function stationRelyingOn(User $user): ?Station
    {
        $managedStationIds = $user->stations()
            ->wherePivot('role', MembershipRole::Manager->value)
            ->whereNull('stations.archived_at')
            ->pluck('stations.id');

        if ($managedStationIds->isEmpty()) {
            return null;
        }

        return Station::query()
            ->whereKey($managedStationIds)
            ->orderBy('name')
            ->lockForUpdate()
            ->get()
            ->first(fn (Station $station): bool => $this->hasOtherMembers($station, $user)
                && ! $this->hasAnotherActiveManager($station, $user));
    }

    /**
     * Archive the non-archived stations whose only member is the given user (nobody else can reach them) and
     * revoke their pending invitations.
     *
     * @return list<int> ids of the archived stations
     */
    public function archiveStationsOnlyUsedBy(User $user): array
    {
        $archived = [];

        foreach ($user->stations()->whereNull('stations.archived_at')->get() as $station) {
            if ($this->hasOtherMembers($station, $user)) {
                continue;
            }

            $station->update(['archived_at' => now()]);
            ArchiveStation::revokePendingInvitations($station);
            $archived[] = $station->id;
        }

        return $archived;
    }

    private function hasOtherMembers(Station $station, User $user): bool
    {
        return $station->users()->whereKeyNot($user->getKey())->exists();
    }

    /**
     * Whether the station keeps a manager whose account is not suspended once the given user stops managing it.
     */
    public function hasAnotherActiveManager(Station $station, User $user): bool
    {
        return $station->users()
            ->wherePivot('role', MembershipRole::Manager->value)
            ->whereKeyNot($user->getKey())
            ->whereNull('users.disabled_at')
            ->exists();
    }
}
