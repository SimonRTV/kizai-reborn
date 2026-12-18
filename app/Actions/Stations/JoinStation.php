<?php

namespace App\Actions\Stations;

use App\Enums\MembershipRole;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Make a user a plain member of a station without an invitation (single-company onboarding).
 */
class JoinStation
{
    public function __construct(private AssignStationTeamRole $assignStationTeamRole) {}

    /**
     * Attach the user as a member without any flag, make the station active and grant the baseline team role.
     *
     * An existing membership keeps its role and flags.
     */
    public function handle(Station $station, User $user): void
    {
        DB::transaction(function () use ($station, $user): void {
            if (! $user->belongsToStation($station)) {
                $station->users()->attach($user, [
                    'role' => MembershipRole::Member->value,
                    'can_auto_approve' => false,
                    'can_self_service' => false,
                ]);
            }

            $user->update(['current_station_id' => $station->id]);
            $user->setRelation('currentStation', $station);
            $this->assignStationTeamRole->handle($user);
        });
    }

    /**
     * The station that accounts created by an administrator join automatically.
     *
     * Only when `stations.auto_join` is enabled, exactly one non-archived station exists and that station still
     * has a manager whose account is not suspended: nobody lands in a station that nobody can run.
     */
    public function automaticStation(): ?Station
    {
        if (! config('stations.auto_join')) {
            return null;
        }

        $stations = Station::query()->whereNull('archived_at')->limit(2)->get();
        $station = $stations->count() === 1 ? $stations->first() : null;

        if ($station === null || ! $this->hasActiveManager($station)) {
            return null;
        }

        return $station;
    }

    private function hasActiveManager(Station $station): bool
    {
        return $station->users()
            ->wherePivot('role', MembershipRole::Manager->value)
            ->whereNull('users.disabled_at')
            ->exists();
    }
}
