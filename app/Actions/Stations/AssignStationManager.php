<?php

namespace App\Actions\Stations;

use App\Actions\Activity\RecordActivity;
use App\Actions\Notifications\SendNotification;
use App\Actions\Users\RecordUserManagementEvent;
use App\Enums\MembershipRole;
use App\Models\Station;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

/**
 * Platform oversight: name an existing account as manager of a station, so a station without an active manager can be repaired.
 */
class AssignStationManager
{
    public function __construct(
        private AssignStationTeamRole $assignStationTeamRole,
        private RecordUserManagementEvent $recordEvent,
        private RecordActivity $recordActivity,
        private SendNotification $sendNotification,
    ) {}

    /**
     * Promote the member to manager, or attach the account as manager (with both flags) when it is not a member yet.
     *
     * An existing membership keeps its flags; an account without an active station lands in this one.
     */
    public function handle(Station $station, User $actor, User $user): void
    {
        DB::transaction(function () use ($station, $actor, $user): void {
            Gate::forUser($actor)->authorize('administer', Station::class);

            // Account first, then station: the same lock order as DisableUser and DeleteUser, which check manager continuity.
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);
            $lockedStation = Station::query()->lockForUpdate()->findOrFail($station->id);

            if ($lockedStation->archived_at !== null) {
                throw ValidationException::withMessages([
                    'user_id' => 'Réactivez d’abord cette station avant de lui nommer un responsable.',
                ]);
            }

            if (! $lockedUser->isActive()) {
                throw ValidationException::withMessages([
                    'user_id' => 'Ce compte est suspendu : réactivez-le avant de le nommer responsable.',
                ]);
            }

            $previousRole = $lockedUser->membershipFor($lockedStation)?->getAttribute('role');
            $this->assignStationTeamRole->handle($lockedUser);

            if ($previousRole === MembershipRole::Manager->value) {
                return;
            }

            if ($previousRole === null) {
                $lockedStation->users()->attach($lockedUser, [
                    'role' => MembershipRole::Manager->value,
                    'can_auto_approve' => true,
                    'can_self_service' => true,
                ]);
            } else {
                $lockedStation->users()->updateExistingPivot($lockedUser->id, ['role' => MembershipRole::Manager->value]);
            }

            if ($lockedUser->current_station_id === null) {
                $lockedUser->update(['current_station_id' => $lockedStation->id]);
            }

            $this->recordActivity->handle('stations', (string) $lockedStation->id, 'manager_assigned', [
                'manager' => ['before' => null, 'after' => $lockedUser->name],
            ], $actor);
            $this->recordEvent->handle(
                $actor,
                $lockedUser,
                'station_manager_assigned',
                __('Named manager of the station :station.', ['station' => $lockedStation->name]),
                ['station_id' => $lockedStation->id, 'previous_role' => $previousRole],
            );

            if (! $actor->is($lockedUser)) {
                $this->sendNotification->handle(
                    $lockedUser,
                    'account',
                    'Vous êtes responsable d’une station',
                    "Un administrateur vous a nommé responsable de la station « {$lockedStation->name} ».",
                    Route::has('station.edit') ? route('station.edit', absolute: false) : null,
                    true,
                    ['station_id' => $lockedStation->id, 'kind' => 'station_manager_assigned'],
                );
            }
        });

        $user->refresh();
    }
}
