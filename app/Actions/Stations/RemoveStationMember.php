<?php

namespace App\Actions\Stations;

use App\Enums\MembershipRole;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Remove a member from a station unless they are its last active manager or still responsible for open reservations.
 * Their incident and maintenance plan assignments in the station are dropped with the membership, so rejoining later grants nothing back.
 */
class RemoveStationMember
{
    public function __construct(
        private OpenReservationResponsibilities $openReservationResponsibilities,
        private EnsureStationManagerContinuity $stationManagerContinuity,
    ) {}

    public function handle(Station $station, User $actor, User $member): void
    {
        DB::transaction(function () use ($station, $actor, $member): void {
            Station::query()->lockForUpdate()->findOrFail($station->id);
            Gate::forUser($actor)->authorize('manageMember', [$station, $member]);

            /** @var User $membershipUser */
            $membershipUser = $station->users()->whereKey($member->id)->firstOrFail();
            $role = $membershipUser->getRelation('pivot')->getAttribute('role');

            if ($role === MembershipRole::Manager->value && ! $this->stationManagerContinuity->hasAnotherActiveManager($station, $member)) {
                throw ValidationException::withMessages([
                    'member' => 'Le dernier responsable actif de la station ne peut pas être retiré.',
                ]);
            }

            if ($this->openReservationResponsibilities->exists($member, $station)) {
                throw ValidationException::withMessages([
                    'member' => 'Annulez ou réglez d’abord les réservations et gardes de matériel actives de ce membre.',
                ]);
            }

            $station->users()->detach($member);
            DB::table('equipment_issue_assignees')
                ->where('user_id', $member->id)
                ->whereIn('equipment_issue_id', $station->equipmentIssues()->select('id'))
                ->delete();
            DB::table('maintenance_plan_assignees')
                ->where('user_id', $member->id)
                ->whereIn('maintenance_plan_id', $station->maintenancePlans()->select('id'))
                ->delete();
        });

        $member->refresh();

        if ($member->current_station_id === $station->id) {
            $member->update(['current_station_id' => $member->stations()->value('stations.id')]);
        }
    }
}
